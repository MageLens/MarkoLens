<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\Exceptions\{InvalidTemplateException, TemplateNotFoundException};
use Marko\View\Twig\ModuleLoader;
use Twig\Error\LoaderError;
use Twig\Loader\{ChainLoader, LoaderInterface};
use Twig\Source;

// Twig can reuse an already loaded PHP class even after switching cache directories.
final readonly class TwigCoverageLoader implements LoaderInterface
{
    public function __construct(private LoaderInterface $loader) {}

    // At resolution, look for a Marko loader anywhere in the chain. At compile
    // time, verify the file Twig actually chose, including any earlier override.
    public static function handles(LoaderInterface $loader, ?Source $source = null): bool
    {
        if ($loader instanceof self) {
            $loader = $loader->loader;
        }
        if ($loader instanceof ChainLoader) {
            return array_any($loader->getLoaders(), static fn ($child) => self::handles($child, $source));
        }
        if (!$loader instanceof ModuleLoader) {
            return false;
        }
        if ($source === null) {
            return true;
        }
        try {
            // Marko's cache key is the absolute path resolved for this name.
            return $loader->getCacheKey($source->getName()) === $source->getPath();
        } catch (LoaderError|InvalidTemplateException|TemplateNotFoundException) {
            return false;
        }
    }

    public function getCacheKey(string $name): string
    {
        return 'markolens:' . $this->loader->getCacheKey($name);
    }

    public function getSourceContext(string $name): Source
    {
        return $this->loader->getSourceContext($name);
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
