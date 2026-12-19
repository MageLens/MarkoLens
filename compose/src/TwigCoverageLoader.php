<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Twig\Loader\LoaderInterface;
use Twig\Source;

// Twig can reuse an already loaded PHP class even after switching cache directories.
final readonly class TwigCoverageLoader implements LoaderInterface
{
    public function __construct(private LoaderInterface $loader) {}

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
