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
use Twig\Source;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

final class TwigLoaderHooks
{
    /** @var WeakMap<Environment, true> */
    private static WeakMap $engines;

    /** @var list<bool> Nested lookups can use different environments. */
    private static array $lookups = [];

    /** @var WeakMap<Source, true> */
    private static WeakMap $sources;

    // Register before the first boot render. Activate each engine after boot.
    public static function register(): void
    {
        self::$engines = new WeakMap();
        self::$sources = new WeakMap();

        // Scope the prefix to Twig's class lookup. Direct callers of Marko's
        // getCacheKey() must still receive the original filesystem path.
        $enter = static function (Environment $engine): void {
            self::$lookups[] = isset(self::$engines[$engine]);
        };
        $leave = static function (): void {
            array_pop(self::$lookups);
        };
        $cacheKey = static function (ModuleLoader $loader, array $params, ?string $key): ?string {
            return $key !== null && end(self::$lookups) ? 'markolens:' . $key : $key;
        };
        // Let Twig choose the winning loader, even in a chain created later.
        $source = static function (ModuleLoader $loader, array $params, ?Source $source): void {
            if ($source !== null) {
                self::$sources[$source] = true;
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(Environment::class, 'getTemplateClass', $enter, $leave)
            || !hook(ModuleLoader::class, 'getCacheKey', post: $cacheKey)
            || !hook(ModuleLoader::class, 'getSourceContext', post: $source)) {
            throw new RuntimeException('Twig coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    public static function track(Environment $engine): bool
    {
        if (!self::hasModuleLoader($engine->getLoader())) {
            return false;
        }
        self::$engines[$engine] = true;
        return true;
    }

    private static function hasModuleLoader(LoaderInterface $loader): bool
    {
        return $loader instanceof ModuleLoader
            || ($loader instanceof ChainLoader && array_any($loader->getLoaders(), self::hasModuleLoader(...)));
    }

    public static function loaded(Source $source): bool
    {
        return isset(self::$sources[$source]);
    }
}
