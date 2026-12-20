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
use Latte\Essential\Nodes\{ForNode, ForeachNode, IfNode, IncludeFileNode};
use Latte\Extension;
use Marko\View\Latte\ModuleLoader;
use RuntimeException;

use function OpenTelemetry\Instrumentation\hook;

final class LatteCoverage extends Extension
{
    /** @var list<array{loader: ?ModuleLoader, name: string, file?: string}> */
    private static array $compiling = [];

    public static function register(): void
    {
        // The same engine can load one file through Marko and FileLoader.
        // Separate the compiled classes without changing either loader or its ID.
        $cache = static function (Engine $engine, array $params, ?string $hash): ?string {
            return $hash !== null && $engine->getLoader() instanceof ModuleLoader ? $hash . '_markolens' : $hash;
        };
        // A compiler pass has no template name. Keep the matching resolution
        // only for this compile, including when a nested compile throws.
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
            $engine->setCacheDirectory(getcwd() . '/storage/markolens/compiled');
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
            $literal = var_export($path, true);
            (new NodeTraverser())->traverse($template, leave: static function (Node $node) use ($literal): Node {
                if ($node instanceof PrintNode || $node instanceof ExpressionAttributeNode
                    || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    $line = $node instanceof ExpressionAttributeNode
                        ? ($node->value->position ?? $node->position)->line
                        : $node->position->line;
                    $probe = new AuxiliaryNode(static function () use ($literal, $line): string {
                        Coverage::addLine($line);
                        return "\\MarkoLens\\Coverage::hit($literal, $line);\n";
                    });
                    return new FragmentNode([$probe, $node]);
                }

                return $node;
            });
        }];
    }
}
