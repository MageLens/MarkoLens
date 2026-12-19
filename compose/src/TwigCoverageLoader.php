<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\Twig\ModuleLoader;
use Twig\Loader\{ChainLoader, LoaderInterface};
use Twig\Source;
use WeakMap;

// Twig can reuse an already loaded PHP class even after switching cache directories.
final class TwigCoverageLoader implements LoaderInterface
{
    /** @var WeakMap<Source, true> */
    private static WeakMap $sources;

    private function __construct(private readonly ModuleLoader $loader)
    {
        self::$sources ??= new WeakMap();
    }

    // Keep references held by the application, including those to nested chains.
    // A null result means the engine has no Marko loader to instrument.
    public static function wrap(LoaderInterface $loader): ?LoaderInterface
    {
        if ($loader instanceof ModuleLoader) {
            return new self($loader);
        }
        if (!$loader instanceof ChainLoader) {
            return $loader instanceof self ? $loader : null;
        }

        $children = $loader->getLoaders();
        $found = false;
        foreach ($children as $key => $child) {
            $wrapped = self::wrap($child);
            if ($wrapped !== null) {
                $children[$key] = $wrapped;
                $found = true;
            }
        }
        if ($children !== $loader->getLoaders()) {
            // ChainLoader exposes append but no setter for its ordered children.
            $loader->__construct($children);
        }
        return $found ? $loader : null;
    }

    public static function loaded(Source $source): bool
    {
        return isset(self::$sources[$source]);
    }

    public function getCacheKey(string $name): string
    {
        return 'markolens:' . $this->loader->getCacheKey($name);
    }

    public function getSourceContext(string $name): Source
    {
        // Twig passes the selected source to the parser. Other loaders can serve
        // the same name or file without inheriting Marko's probes.
        $source = $this->loader->getSourceContext($name);
        self::$sources[$source] = true;
        return $source;
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->loader->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        return $this->loader->exists($name);
    }
}
