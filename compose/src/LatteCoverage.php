<?php

declare(strict_types=1);

namespace MarkoLens;

use Latte\Compiler\{Node, NodeTraverser, PrintContext};
use Latte\Compiler\Nodes\{AreaNode, FragmentNode, PrintNode, TemplateNode};
use Latte\Essential\Nodes\{ForNode, ForeachNode, IfNode, IncludeFileNode};
use Latte\Extension;

final class LatteCoverage extends Extension
{
    public function getPasses(): array
    {
        return ['markolens' => static function (TemplateNode $template): void {
            (new NodeTraverser())->traverse($template, leave: static function (Node $node): Node {
                if ($node instanceof PrintNode || $node instanceof IfNode || $node instanceof ForNode
                    || $node instanceof ForeachNode || $node instanceof IncludeFileNode) {
                    return new FragmentNode([new LatteProbe($node->position->line), $node]);
                }

                return $node;
            });
        }];
    }
}

final class LatteProbe extends AreaNode
{
    public function __construct(private int $line) {}

    public function print(PrintContext $context): string
    {
        return Coverage::probe($this->line, '$this->getName()');
    }

    public function &getIterator(): \Generator
    {
        false && yield;
    }
}
