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

final class LatteCoverage extends Extension
{
    private bool $measure = false;

    public function beforeCompile(Engine $engine): void
    {
        // A factory can repurpose a resolved Marko engine with setLoader().
        $this->measure = $engine->getLoader() instanceof ModuleLoader;
    }

    public function getPasses(): array
    {
        if (!$this->measure) {
            return [];
        }
        return ['markolens' => static function (TemplateNode $template): void {
            (new NodeTraverser())->traverse($template, leave: static function (Node $node): Node {
                if ($node instanceof PrintNode || $node instanceof ExpressionAttributeNode
                    || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    $line = $node instanceof ExpressionAttributeNode
                        ? ($node->value->position ?? $node->position)->line
                        : $node->position->line;
                    $probe = new AuxiliaryNode(static fn () => Coverage::probe($line, '$this->getName()'));
                    return new FragmentNode([$probe, $node]);
                }

                return $node;
            });
        }];
    }
}
