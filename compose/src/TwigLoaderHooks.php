<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\Exceptions\TemplateNotFoundException;
use Marko\View\Twig\ModuleLoader;
use RuntimeException;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

final class TwigLoaderHooks
{
    /** @var WeakMap<Environment, self> */
    private static WeakMap $engines;

    /** @var list<?bool> Nested class lookups. Null until a loader returns a key. */
    private static array $lookups = [];

    /** @var WeakMap<Source, true> */
    private static WeakMap $sources;

    private bool $active = false;

    private function __construct(private readonly string $cache) {}

    // Register before the first boot render. Track container engines after boot.
    public static function register(): void
    {
        self::$engines = new WeakMap();
        self::$sources = new WeakMap();

        $enter = static function (): void {
            self::$lookups[] = null;
        };
        $cacheKey = static function (LoaderInterface $loader, array $params, ?string $key): void {
            // The winning child returns its key before the enclosing chains.
            if ($key !== null && self::$lookups) {
                self::$lookups[array_key_last(self::$lookups)] ??= $loader instanceof ModuleLoader;
            }
        };
        $leave = static function (Environment $engine, array $params, ?string $class): ?string {
            try {
                if ($class === null || !isset(self::$engines[$engine])) {
                    return $class;
                }
                return self::$engines[$engine]->templateClass($engine, $params[0], $class);
            } finally {
                array_pop(self::$lookups);
            }
        };
        $source = static function (ModuleLoader $loader, array $params, ?Source $source): void {
            if ($source !== null) {
                self::$sources[$source] = true;
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(Environment::class, 'getTemplateClass', $enter, $leave)
            || !hook(LoaderInterface::class, 'getCacheKey', post: $cacheKey)
            || !hook(ModuleLoader::class, 'getSourceContext', post: $source)) {
            throw new RuntimeException('Twig coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    public static function track(Environment $engine, string $cache): void
    {
        self::$engines[$engine] = new self($cache);
    }

    private function templateClass(Environment $engine, string $name, string $class): string
    {
        // After removeCache(), Twig skips the loader. Resolve just the loader
        // choice through the same hook, preserving Twig's invalidation key.
        if (array_last(self::$lookups) === null) {
            try {
                $engine->getLoader()->getCacheKey($name);
            } catch (LoaderError|TemplateNotFoundException) {
                // A cached name may be absent from a temporarily installed loader.
                return $class;
            }
        }
        if (!array_last(self::$lookups)) {
            return $class;
        }
        // An environment can finish boot on a filesystem-only chain.
        if (!$this->active) {
            TwigRuntime::instrument($engine, $this->cache);
            $this->active = true;
        }
        return 'MarkoLens' . $class;
    }

    public static function loaded(Source $source): bool
    {
        return isset(self::$sources[$source]);
    }
}
