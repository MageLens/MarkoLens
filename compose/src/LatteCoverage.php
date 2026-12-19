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
use Latte\Essential\Nodes\{ForNode, ForeachNode, IfNode, IncludeFileNode};
use Latte\Extension;
use Latte\Loader;
use Latte\Runtime\Template;
use Marko\View\Latte\ModuleLoader;

// Latte chooses the compiled PHP class before running compiler passes. The
// same file can also be rendered through FileLoader on this very engine.
final readonly class LatteCoverageLoader implements Loader
{
    public function __construct(private ModuleLoader $loader) {}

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
    // A loader saved at boot can share a compiled class with FileLoader.
    // The active loader at execution determines whether this render counts.
    public static function hit(Template $template, int $line): void
    {
        $loader = $template->getEngine()->getLoader();
        if ($loader instanceof LatteCoverageLoader || $loader instanceof ModuleLoader) {
            Coverage::hit($template->getName(), $line);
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
