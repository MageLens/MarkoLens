<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\Twig\ModuleLoader;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\LoaderInterface;
use Twig\Template;
use Twig\TemplateWrapper;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

final class TwigLoaderHooks
{
    /** @var list<?bool> Each nested load starts without a loader decision. */
    private static array $loads = [];

    /** @var WeakMap<Template, bool> Initial selection for wrappers retained across loader changes. */
    private static WeakMap $origins;

    /** @var WeakMap<Template, bool> A second loader can return the very same template object. */
    private static WeakMap $aliases;

    public static function register(): void
    {
        self::$origins = new WeakMap();
        self::$aliases = new WeakMap();
        $prepared = new WeakMap();

        // Observe Twig's own lookups. The winning child returns before the chain.
        // On the first load after removeCache(), only the source is requested.
        $enter = static function (): void {
            self::$loads[] = null;
        };
        $resolved = static function (LoaderInterface $loader, array $params, mixed $result): void {
            if ($result !== null && self::$loads) {
                self::$loads[array_key_last(self::$loads)] ??= $loader instanceof ModuleLoader;
            }
        };
        $leave = static function (Environment|Template $caller, array $params, TemplateWrapper|Template|null $result): void {
            $marko = array_pop(self::$loads);
            // A wrapper or invalidation key may bypass lookup entirely. Respect
            // the template Twig already selected instead of querying the loader.
            if ($marko === null || $result === null) {
                return;
            }
            $template = $result instanceof TemplateWrapper ? $result->unwrap($caller) : $result;
            self::$origins[$template] ??= $marko;
            if (self::$origins[$template] === $marko) {
                unset(self::$aliases[$template]);
            } else {
                self::$aliases[$template] = $marko;
            }
        };
        $changed = static function (Environment $engine): void {
            // A temporary preview must not change subsequent direct calls to
            // a saved wrapper. Other environments retain their own selection.
            foreach (self::$aliases as $template => $_) {
                if ($template->isOwnedBy($engine)) {
                    unset(self::$aliases[$template]);
                }
            }
        };

        // Either loader can compile a shared file first. Prepare the parser
        // only at compilation, leaving Twig's class names and cache untouched.
        $compile = static function (Environment $engine, array $params) use ($prepared): void {
            if (!isset($prepared[$engine]) && Coverage::projectPath($params[0]->getPath()) !== null) {
                TwigRuntime::instrument($engine);
                $prepared[$engine] = true;
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(Environment::class, 'load', $enter, $leave)
            || !hook(Template::class, 'load', $enter, $leave)
            || !hook(Environment::class, 'setLoader', post: $changed)
            || !hook(LoaderInterface::class, 'getCacheKey', post: $resolved)
            || !hook(LoaderInterface::class, 'getSourceContext', post: $resolved)
            || !hook(Environment::class, 'compileSource', $compile)) {
            throw new RuntimeException('Twig coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    public static function hit(Template $template, string $path, int $line): true
    {
        if (self::$aliases[$template] ?? self::$origins[$template] ?? false) {
            Coverage::hit($path, $line);
        }
        return true;
    }
}
