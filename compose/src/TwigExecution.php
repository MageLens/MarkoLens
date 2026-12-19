<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Twig\Environment;
use Twig\Loader\LoaderInterface;
use Twig\Template;
use WeakMap;

/** One native Twig template can serve several loaders and recursive renders. */
final class TwigExecution
{
    /** @var WeakMap<Template, self> */
    private static WeakMap $templates;

    /** @var WeakMap<LoaderInterface, bool> */
    private WeakMap $selections;
    private ?bool $origin = null;
    private ?self $enclosing = null;

    /** @var list<bool> Eligibility stays fixed for the duration of a display. */
    private array $active = [];

    private function __construct()
    {
        $this->selections = new WeakMap();
    }

    public static function of(Template $template): self
    {
        self::$templates ??= new WeakMap();
        return self::$templates[$template] ??= new self();
    }

    public function select(LoaderInterface $loader, bool $marko): void
    {
        // Twig can reuse a retained wrapper or invalidation key without asking
        // the new loader. Otherwise each loader keeps its own last selection.
        $this->origin ??= $marko;
        $this->selections[$loader] = $marko;
    }

    public function inheritFrom(self $enclosing): void
    {
        // An embed is compiled from its enclosing source. Resolve its context
        // when execution starts, including when renderBlock() skips doDisplay().
        $this->enclosing = $enclosing;
    }

    private function selected(Environment $engine): bool
    {
        return $this->enclosing?->current($engine) ?? $this->selections[$engine->getLoader()] ?? $this->origin ?? false;
    }

    private function current(Environment $engine): bool
    {
        return array_last($this->active) ?? $this->selected($engine);
    }

    public function enter(Environment $engine): void
    {
        $this->active[] = $this->selected($engine);
    }

    public function leave(): void
    {
        array_pop($this->active);
    }

    public function hit(Environment $engine, string $path, int $line): true
    {
        // Standalone macro and block calls can run outside doDisplay().
        if ($this->current($engine)) {
            Coverage::hit($path, $line);
        }
        return true;
    }
}
