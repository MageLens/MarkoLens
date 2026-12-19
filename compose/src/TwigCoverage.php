<?php

declare(strict_types=1);

namespace MarkoLens;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Node\{ForNode, IfNode, IncludeNode, Node, Nodes, PrintNode};
use Twig\NodeVisitor\NodeVisitorInterface;

final class TwigCoverage implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof PrintNode || $node instanceof IfNode
            || $node instanceof ForNode || $node instanceof IncludeNode) {
            $line = $node->getTemplateLine();
            return new Nodes([new TwigProbe([], [], $line), $node], $line);
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 10;
    }
}

#[YieldReady]
final class TwigProbe extends Node
{
    public function compile(Compiler $compiler): void
    {
        $compiler->write(Coverage::probe($this->getTemplateLine(), '$this->getTemplateName()'));
    }
}
