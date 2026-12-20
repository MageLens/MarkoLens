<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Latte\Compiler\{Node, NodeTraverser};
use Latte\Compiler\Nodes\{AuxiliaryNode, FragmentNode, PrintNode, TemplateNode};
use Latte\Compiler\Nodes\Html\ExpressionAttributeNode;
use Latte\Engine;
use Latte\Essential\Nodes\{
    ForNode, ForeachNode, IfNode, IncludeFileNode, IterateWhileNode, NAttrNode, NClassNode, WhileNode
};
use Latte\Extension;
use Marko\View\Latte\ModuleLoader;
use RuntimeException;

use function OpenTelemetry\Instrumentation\hook;

final class LatteLineMap
{
    /** @var array<int, int> */
    public array $lines = [];

    public function __construct(public readonly string $path) {}
}

final class LatteInventory
{
    /** @var list<?LatteLineMap> Unrelated nested calls suspend collection. */
    private array $generating = [];

    /** @var array<string, LatteLineMap> Maps keyed by the PHP returned by generate(). */
    public array $maps = [];

    public function __construct(private readonly Engine $engine, private readonly string $name) {}

    public function begin(Engine $engine, string $name, ?string $path): void
    {
        // A static template has a source even when it emits no probes.
        $this->generating[] = $engine === $this->engine && $name === $this->name && $path !== null
            ? new LatteLineMap($path) : null;
    }

    public function record(string $path, int $line): void
    {
        $map = end($this->generating);
        if (!$map) {
            return;
        }
        if ($map->path !== $path) {
            throw new RuntimeException("Unexpected Latte probe for $path while generating {$map->path}");
        }
        $map->lines[$line] = 0;
    }

    public function finish(?string $php): void
    {
        $map = array_pop($this->generating);
        if ($php !== null && $map !== null) {
            // A generate() override can return its parent's PHP unchanged.
            $this->maps[$php] ??= $map;
        }
    }
}

final class LatteCoverage extends Extension
{
    /** @var list<array{loader: ?ModuleLoader, name: string, file?: string, path?: string}> */
    private static array $compiling = [];
    private static ?LatteInventory $inventory = null;

    /** @return array<int, int> */
    public static function linesFor(Engine $engine, string $name, string $path): array
    {
        $previous = self::$inventory;
        self::$inventory = new LatteInventory($engine, $name);
        try {
            // A recursive compile can generate other PHP for this same name.
            $php = $engine->compile($name);
            $map = self::$inventory->maps[$php] ?? null;
        } finally {
            self::$inventory = $previous;
        }
        if ($map?->path !== $path) {
            throw new RuntimeException("Latte compiled a different source for $name than the inventoried file $path");
        }
        ksort($map->lines);
        return $map->lines;
    }

    public static function register(): void
    {
        // The same engine can load one file through Marko and FileLoader.
        // Separate the compiled classes without changing either loader or its ID.
        $cache = static function (Engine $engine, array $params, ?string $hash): ?string {
            return $hash !== null && $engine->getLoader() instanceof ModuleLoader ? $hash . '_markolens' : $hash;
        };
        // A compiler pass has no template name. A nested compile needs its
        // own frame even if it uses the same engine, loader and name.
        $begin = static function (Engine $engine, array $params): void {
            self::prepare($engine);
            $loader = $engine->getLoader();
            self::$compiling[] = [
                'loader' => $loader instanceof ModuleLoader ? $loader : null,
                'name' => $params[0],
            ];
        };
        $end = static function (): void {
            array_pop(self::$compiling);
        };
        // A later pass may replace the root node. Collect the probes Latte
        // prints during each generate() call independently of node identity.
        $generating = static function (Engine $engine, array $params): void {
            $source = end(self::$compiling);
            $path = $source && $source['name'] === $params[1] ? ($source['path'] ?? null) : null;
            self::$inventory?->begin($engine, $params[1], $path);
        };
        $generated = static function (Engine $engine, array $params, ?string $php): void {
            self::$inventory?->finish($php);
        };
        // Observe the resolver call made by getContent(). Cache IDs may be opaque.
        $resolved = static function (ModuleLoader $loader, array $params, ?string $file): void {
            $key = array_key_last(self::$compiling);
            if ($key !== null && self::$compiling[$key]['loader'] === $loader
                && self::$compiling[$key]['name'] === $params[0]) {
                self::$compiling[$key]['file'] ??= $file;
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(Engine::class, 'generateTemplateHash', pre: self::prepare(...), post: $cache)
            || !hook(Engine::class, 'compile', pre: $begin, post: $end)
            || !hook(Engine::class, 'generate', pre: $generating, post: $generated)
            || !hook(ModuleLoader::class, 'resolvePath', post: $resolved)) {
            throw new RuntimeException('Latte coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    // Either a cache lookup or a direct compile can happen before the
    // application registers the engine with its container.
    private static function prepare(Engine $engine): void
    {
        if ($engine->getLoader() instanceof ModuleLoader
            && !array_any($engine->getExtensions(), static fn (Extension $extension) => $extension instanceof self)) {
            $engine->addExtension(new self());
        }
    }

    public function getPasses(): array
    {
        return ['markolens' => static function (TemplateNode $template): void {
            $source = end(self::$compiling);
            if ($source === false || $source['loader'] === null) {
                return;
            }
            $path = Coverage::projectPath($source['file'] ?? '')
                ?? throw new RuntimeException("Cannot identify a project template: {$source['name']}");
            self::$compiling[array_key_last(self::$compiling)]['path'] = $path;
            $literal = var_export($path, true);
            (new NodeTraverser())->traverse($template, leave: static function (Node $node) use ($literal, $path): Node {
                if ($node instanceof PrintNode || $node instanceof ExpressionAttributeNode
                    || $node instanceof NAttrNode || $node instanceof NClassNode
                    || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof WhileNode || $node instanceof IterateWhileNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    $line = $node instanceof ExpressionAttributeNode
                        ? ($node->value->position ?? $node->position)->line
                        : $node->position->line;
                    $probe = new AuxiliaryNode(static function () use ($literal, $line, $path): string {
                        self::$inventory?->record($path, $line);
                        return "\\MarkoLens\\Coverage::hit($literal, $line);\n";
                    });
                    return new FragmentNode([$probe, $node]);
                }

                return $node;
            });
        }];
    }
}
