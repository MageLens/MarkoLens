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
use Twig\Loader\{ChainLoader, LoaderInterface};
use Twig\Template;
use Twig\TemplateWrapper;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

require_once __DIR__ . '/TwigExecution.php';

final class TwigLoaderHooks
{
    /** @var list<array{LoaderInterface, bool}|null> One decision per nested load. */
    private static array $loads = [];

    /** @var WeakMap<ChainLoader, list<LoaderInterface>> */
    private static WeakMap $chains;

    public static function children(ChainLoader $loader): array
    {
        return self::$chains[$loader] ?? [];
    }

    public static function register(): void
    {
        $prepared = new WeakMap();
        self::$chains = new WeakMap();
        // Observe composition without calling getLoaders(), which can consume
        // an application's lazy iterator before Twig ever uses the chain.
        $composed = static function (ChainLoader $loader, array $params): void {
            if (is_array($params[0] ?? null)) {
                self::$chains[$loader] = $params[0];
            }
        };
        $appended = static function (ChainLoader $loader, array $params): void {
            self::$chains[$loader] ??= [];
            self::$chains[$loader][] = $params[0];
        };
        $materialized = static function (ChainLoader $loader, array $params, ?array $children): void {
            // Twig has consumed any lazy iterator and included appended loaders.
            if ($children !== null) {
                self::$chains[$loader] = $children;
            }
        };
        $enter = static function (): void {
            self::$loads[] = null;
        };
        $resolved = static function (LoaderInterface $loader, array $params, mixed $result): void {
            if ($result !== null && self::$loads) {
                // In a chain, the first successful return identifies the winning
                // child. The last return identifies the environment's loader.
                $index = array_key_last(self::$loads);
                $marko = self::$loads[$index][1] ?? $loader instanceof ModuleLoader;
                self::$loads[$index] = [$loader, $marko];
            }
        };
        $leave = static function (Environment|Template $caller, array $params, TemplateWrapper|Template|null $result): void {
            $selection = array_pop(self::$loads);
            if ($result === null || ($result instanceof TemplateWrapper && $selection === null)) {
                return;
            }
            $template = $result instanceof TemplateWrapper ? $result->unwrap($caller) : $result;
            $target = TwigExecution::of($template);
            if ($caller instanceof Template) {
                $owner = TwigExecution::of($caller);
                if (isset($params[2]) && $params[0] === $caller->getTemplateName()) {
                    // Twig loads an embed by index from its enclosing compiled file.
                    $target->inheritFrom($owner);
                    return;
                }
                if ($owner->bind($target, $selection)) {
                    return;
                }
            }
            if ($selection !== null) {
                $target->select(...$selection);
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
            || !hook(ChainLoader::class, '__construct', post: $composed)
            || !hook(ChainLoader::class, 'addLoader', post: $appended)
            || !hook(ChainLoader::class, 'getLoaders', post: $materialized)
            || !hook(LoaderInterface::class, 'getCacheKey', post: $resolved)
            || !hook(LoaderInterface::class, 'getSourceContext', post: $resolved)
            || !hook(Environment::class, 'compileSource', $compile)) {
            throw new RuntimeException('Twig coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }
}
