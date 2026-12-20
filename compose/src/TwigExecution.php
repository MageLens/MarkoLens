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
    private ?bool $latest = null;
    private ?self $enclosing = null;

    private TwigScope $scope;

    /** @var array<string, array{self, bool}> Imports Twig retains on the template for later block calls. */
    private array $imports = [];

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

    public function importing(?string $alias, bool $global = false, ?Environment $engine = null): void
    {
        $this->scope->importing = $alias;
        $this->scope->importEngine = $engine;
        $this->scope->global = $global;
        if ($alias !== null) {
            // An import of _self can shadow a previous alias without a load.
            unset($this->scope->imports[$alias]);
            if ($global) {
                unset($this->imports[$alias]);
            }
        }
    }

    public function importEngine(): ?Environment
    {
        return $this->scope->importEngine;
    }

    /** @param array{LoaderInterface, bool}|null $selection */
    public function bind(self $target, ?array $selection): bool
    {
        $alias = $this->scope->importing;
        if ($alias === null) {
            return false;
        }
        // After removeCache(), the first import may be the only load that
        // consults the loader. Later aliases and includes reuse that selection.
        // Importing an existing template must leave its owner's choice intact.
        if ($selection !== null && $target->latest === null) {
            $target->select(...$selection);
        }
        // A saved wrapper bypasses resolution. Use the same execution and
        // loader evidence as a display, even after a filesystem preview.
        $marko = $selection[1] ?? $target->current($this->scope->importEngine);
        $this->scope->imports[$alias] = [$target, $marko];
        if ($this->scope->global) {
            $this->imports[$alias] = [$target, $marko];
        }
        return true;
    }

    public function macro(string $alias, MacroNamespace $namespace): MacroNamespace|TwigMacroInvocation
    {
        if (isset($this->scope->imports[$alias])) {
            return new TwigMacroInvocation($namespace, ...$this->scope->imports[$alias]);
        }
        // A self macro inherits eligibility but has its own local imports.
        return $this->scope->marko === null
            ? $namespace
            : new TwigMacroInvocation($namespace, $this, $this->scope->marko);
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

    private function current(?Environment $engine): bool
    {
        return $this->scope->marko ?? $this->enclosing?->current($engine)
            ?? ($engine ? $this->selected($engine->getLoader()) : null) ?? $this->latest ?? false;
    }

    // Twig passes the evaluated name straight to its local block dispatcher.
    // Only that block can inherit this alias, even when both loaders share $this.
    public function localBlock(mixed $name): mixed
    {
        if ($this->scope->loader === null && is_string($name)) {
            $this->scope->localBlock = $name;
        }
        return $name;
    }

    public function enter(Environment $engine, ?string $block = null): void
    {
        if ($block !== null && $block === $this->scope->localBlock && $this->scope->marko !== null) {
            $this->scope->localBlock = null;
            $this->push($this->scope->marko);
            return;
        }
        $loader = $engine->getLoader();
        $this->push($this->enclosing?->current($engine) ?? $this->selected($loader) ?? $this->latest ?? false, $loader);
    }

    public function push(bool $marko, ?LoaderInterface $loader = null): void
    {
        // Twig initializes each display, block and macro from its template imports.
        $this->scope = new TwigScope($this->scope, $marko, $loader, $this->imports);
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
    public ?string $localBlock = null;
    public ?string $importing = null;
    public ?Environment $importEngine = null;
    public bool $global = false;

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
