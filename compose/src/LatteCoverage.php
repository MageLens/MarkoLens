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
use Latte\Loader;
use Latte\Runtime\Template;
use Marko\View\Latte\ModuleLoader;
use RuntimeException;
use WeakMap;

use function OpenTelemetry\Instrumentation\hook;

// Latte chooses the compiled PHP class before running compiler passes. The
// same file can also be rendered through FileLoader on this very engine.
final readonly class LatteCoverageLoader implements Loader
{
    public function __construct(public ModuleLoader $loader) {}

    public function getUniqueId(string $name): string
    {
        return 'markolens:' . $this->loader->getUniqueId($name);
    }

    public function getContent(string $name): string
    {
        return $this->loader->getContent($name);
    }

    public function getReferredName(string $name, string $referringName): string
    {
        return $this->loader->getReferredName($name, $referringName);
    }
}

final class LatteCoverage extends Extension
{
    /** @var WeakMap<Template, string> */
    private static WeakMap $sources;

    public static function register(): void
    {
        // Latte asks the loader for the physical cache identity even on a
        // cache hit. Observe Marko's answer before our cache prefix is added.
        self::$sources = new WeakMap();
        $files = new WeakMap();
        $resolved = static function (ModuleLoader $loader, array $params, ?string $file) use ($files): void {
            if ($file !== null) {
                $files[$loader] ??= [];
                $files[$loader][$params[0]] = $file;
            }
        };
        $created = static function (Engine $engine, array $params, ?Template $template) use ($files): void {
            $loader = $engine->getLoader();
            if ($loader instanceof LatteCoverageLoader) {
                $loader = $loader->loader;
            }
            if ($template !== null && $loader instanceof ModuleLoader) {
                self::$sources[$template] = Coverage::projectPath($files[$loader][$template->getName()] ?? '') ?? '';
            }
        };
        if (!function_exists('OpenTelemetry\\Instrumentation\\hook')
            || !hook(ModuleLoader::class, 'getUniqueId', post: $resolved)
            || !hook(Engine::class, 'createTemplate', post: $created)) {
            throw new RuntimeException('Latte coverage requires the OpenTelemetry hook extension. Rebuild the web image.');
        }
    }

    // A filesystem preview may share a class with a restored Marko loader.
    // Only the template instance selected by Marko has a recorded source.
    public static function hit(Template $template, int $line): void
    {
        $path = self::$sources[$template] ?? null;
        if ($path === '') {
            throw new RuntimeException("Cannot identify a project template: {$template->getName()}");
        }
        if ($path !== null) {
            Coverage::hit($path, $line);
        }
    }

    public function getPasses(): array
    {
        return ['markolens' => static function (TemplateNode $template): void {
            (new NodeTraverser())->traverse($template, leave: static function (Node $node): Node {
                if ($node instanceof PrintNode || $node instanceof ExpressionAttributeNode
                    || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    $line = $node instanceof ExpressionAttributeNode
                        ? ($node->value->position ?? $node->position)->line
                        : $node->position->line;
                    $probe = new AuxiliaryNode(static function () use ($line): string {
                        Coverage::addLine($line);
                        return "\\MarkoLens\\LatteCoverage::hit(\$this, $line);\n";
                    });
                    return new FragmentNode([$probe, $node]);
                }

                return $node;
            });
        }];
    }
}
