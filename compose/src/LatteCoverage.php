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
    public ?string $path = null;

    /** @var array<int, int> */
    public array $lines = [];
}

final class LatteInventory
{
    /** @var array<string, LatteLineMap> Maps keyed by the PHP returned by each completed compile. */
    public array $maps = [];

    public function __construct(public readonly Engine $engine, public readonly string $name) {}
}

final class LatteCoverage extends Extension
{
    /** @var list<array{loader: ?ModuleLoader, name: string, file?: string, map: ?LatteLineMap}> */
    private static array $compiling = [];
    private static ?LatteInventory $inventory = null;

    /** @return array<int, int> */
    public static function linesFor(Engine $engine, string $name, string $path): array
    {
        $previous = self::$inventory;
        self::$inventory = new LatteInventory($engine, $name);
        try {
            // Both the override and parent::compile() trigger hooks. Only the
            // returned PHP identifies which compile the override used.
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
            $inventory = self::$inventory;
            self::$compiling[] = [
                'loader' => $loader instanceof ModuleLoader ? $loader : null,
                'name' => $params[0],
                'map' => $inventory?->engine === $engine && $inventory->name === $params[0]
                    ? new LatteLineMap() : null,
            ];
        };
        $end = static function (Engine $engine, array $params, ?string $php): void {
            $map = array_pop(self::$compiling)['map'];
            if ($php !== null && $map?->path !== null) {
                self::$inventory->maps[$php] = $map;
            }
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
            $map = $source['map'];
            if ($map !== null) {
                $map->path = $path;
            }
            $literal = var_export($path, true);
            (new NodeTraverser())->traverse($template, leave: static function (Node $node) use ($literal, $map): Node {
                if ($node instanceof PrintNode || $node instanceof ExpressionAttributeNode
                    || $node instanceof NAttrNode || $node instanceof NClassNode
                    || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof WhileNode || $node instanceof IterateWhileNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    $line = $node instanceof ExpressionAttributeNode
                        ? ($node->value->position ?? $node->position)->line
                        : $node->position->line;
                    $probe = new AuxiliaryNode(static function () use ($literal, $line, $map): string {
                        if ($map !== null) {
                            $map->lines[$line] = 0;
                        }
                        return "\\MarkoLens\\Coverage::hit($literal, $line);\n";
                    });
                    return new FragmentNode([$probe, $node]);
                }

                return $node;
            });
        }];
    }
}
