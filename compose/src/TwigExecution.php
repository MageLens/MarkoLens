<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Twig\Environment;
use Twig\Loader\{ChainLoader, LoaderInterface};
use Twig\MacroNamespace;
use Twig\Template;
use WeakMap;

/** One native Twig template can serve several loaders and recursive renders. */
final class TwigExecution
{
    /** @var WeakMap<Template, self> */
    private static WeakMap $templates;

    /** @var WeakMap<LoaderInterface, bool> */
    private WeakMap $selections;
    private bool $latest = false;
    private ?self $enclosing = null;

    private TwigScope $scope;

    private function __construct()
    {
        $this->selections = new WeakMap();
        $this->scope = new TwigScope();
    }

    public static function of(Template $template): self
    {
        self::$templates ??= new WeakMap();
        return self::$templates[$template] ??= new self();
    }

    public function select(LoaderInterface $loader, bool $marko): void
    {
        $this->latest = $this->selections[$loader] = $marko;
    }

    public function importing(?string $alias): void
    {
        $this->scope->importing = $alias;
        if ($alias !== null) {
            // An import of _self can shadow a previous alias without a load.
            unset($this->scope->imports[$alias]);
        }
    }

    public function bind(self $target, bool $marko): bool
    {
        $alias = $this->scope->importing;
        if ($alias === null) {
            return false;
        }
        $this->scope->imports[$alias] = [$target, $marko];
        return true;
    }

    public function macro(string $alias, MacroNamespace $namespace): MacroNamespace|TwigMacroInvocation
    {
        if (!isset($this->scope->imports[$alias])) {
            return $namespace;
        }
        return new TwigMacroInvocation($namespace, ...$this->scope->imports[$alias]);
    }

    public function inheritFrom(self $enclosing): void
    {
        // An embed is compiled from its enclosing source. Resolve its context
        // when execution starts, including when renderBlock() skips doDisplay().
        $this->enclosing = $enclosing;
    }

    private function selected(LoaderInterface $loader): ?bool
    {
        if (isset($this->selections[$loader])) {
            return $this->selections[$loader];
        }
        // A saved wrapper needs no new resolution. A composed loader may
        // contain a loader that already selected this exact template.
        if ($loader instanceof ChainLoader) {
            foreach (TwigLoaderHooks::children($loader) as $child) {
                if (($choice = $this->selected($child)) !== null) {
                    return $choice;
                }
            }
        }
        return null;
    }

    private function current(Environment $engine): bool
    {
        return $this->scope->marko ?? $this->selected($engine->getLoader()) ?? $this->latest;
    }

    public function enter(Environment $engine): void
    {
        $loader = $engine->getLoader();
        $this->push($this->enclosing?->current($engine) ?? $this->selected($loader) ?? $this->latest, $loader);
    }

    public function push(bool $marko, ?LoaderInterface $loader = null): void
    {
        $this->scope = new TwigScope($this->scope, $marko, $loader, $this->scope->imports);
    }

    public function leave(): void
    {
        $this->scope = $this->scope->parent;
        if ($this->scope->loader !== null) {
            // Re-entry through the very same chain can have selected a
            // different child. Resume the owner's selection for its blocks.
            $this->select($this->scope->loader, $this->scope->marko);
        }
    }

    public function hit(Environment $engine, string $path, int $line): true
    {
        if ($this->current($engine)) {
            Coverage::hit($path, $line);
        }
        return true;
    }
}

// A local import shadows its enclosing alias only until this scope returns.
final class TwigScope
{
    public ?string $importing = null;

    /** @param array<string, array{TwigExecution, bool}> $imports */
    public function __construct(
        public readonly ?self $parent = null,
        public readonly ?bool $marko = null,
        public readonly ?LoaderInterface $loader = null,
        public array $imports = [],
    ) {}
}

// Twig evaluates arguments in the caller's scope. Enter the imported scope
// only when PHP dispatches the call, after all argument expressions have run.
final readonly class TwigMacroInvocation
{
    public function __construct(
        private MacroNamespace $namespace,
        private TwigExecution $target,
        private bool $marko,
    ) {}

    public function call(...$arguments): mixed
    {
        $this->target->push($this->marko);
        try {
            return $this->namespace->call(...$arguments);
        } finally {
            $this->target->leave();
        }
    }
}
