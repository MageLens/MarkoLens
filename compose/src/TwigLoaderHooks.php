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
use Twig\Source;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

final class TwigLoaderHooks
{
    /** @var list<bool> Whether Marko supplied a key for each nested class lookup. */
    private static array $lookups = [];

    /** @var WeakMap<Source, true> */
    private static WeakMap $sources;

    public static function register(): void
    {
        self::$sources = new WeakMap();
        $prepared = new WeakMap();

        // Separate Marko and filesystem classes only when Twig asks a loader
        // for its key. After removeCache() Twig owns the per-name key and can
        // reuse the same template even if the application changes loaders.
        $enter = static function (): void {
            self::$lookups[] = false;
        };
        $cacheKey = static function (ModuleLoader $loader, array $params, ?string $key): void {
            if ($key !== null && self::$lookups) {
                self::$lookups[array_key_last(self::$lookups)] = true;
            }
        };
        $leave = static function (Environment $engine, array $params, ?string $class): ?string {
            return array_pop(self::$lookups) && $class !== null ? 'MarkoLens' . $class : $class;
        };

        // Compile probes from the source actually selected, including wrappers
        // retained during boot. A cache hit needs no parser or loader changes.
        $source = static function (ModuleLoader $loader, array $params, ?Source $source): void {
            if ($source !== null) {
                self::$sources[$source] = true;
            }
        };
        $compile = static function (Environment $engine, array $params) use ($prepared): void {
            if (isset(self::$sources[$params[0]]) && !isset($prepared[$engine])) {
                TwigRuntime::instrument($engine);
                $prepared[$engine] = true;
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(Environment::class, 'getTemplateClass', $enter, $leave)
            || !hook(ModuleLoader::class, 'getCacheKey', post: $cacheKey)
            || !hook(ModuleLoader::class, 'getSourceContext', post: $source)
            || !hook(Environment::class, 'compileSource', $compile)) {
            throw new RuntimeException('Twig coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    public static function loaded(Source $source): bool
    {
        return isset(self::$sources[$source]);
    }
}
