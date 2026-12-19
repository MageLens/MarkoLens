<?php

declare(strict_types=1);

namespace MarkoLens;

use MageLens\TwigCodeCoverage\TemplateParser;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Node\{ForNode, IfNode, IncludeNode, Node, Nodes, PrintNode};
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Source;
use WeakMap;

final class TwigRuntime implements NodeVisitorInterface
{
    public static function sourceMap(Environment $env, Source $source): array
    {
        static $maps = new WeakMap();
        return $maps[$source] ??= (new TemplateParser($env))->parse($source);
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof IfNode) {
            // Twig alternates condition and body nodes. A probe inside the condition
            // runs even when it is false, but only if execution reaches that test.
            $tests = $node->getNode('tests');
            for ($i = 0; $i < count($tests); $i += 2) {
                $condition = $tests->getNode((string) $i);
                $line = $i === 0 ? $node->getTemplateLine() : $condition->getTemplateLine();
                $tests->setNode((string) $i, new TwigProbe(['condition' => $condition], ['elseif' => $i > 0], $line));
            }
        } elseif ($node instanceof PrintNode || $node instanceof ForNode || $node instanceof IncludeNode) {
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
        $line = $this->getTemplateLine();
        if ($this->hasNode('condition') && $this->getAttribute('elseif')) {
            // Twig retains the expression line, which can follow the opening tag.
            // Ask the shared parser only at compile time, never during its AST walk.
            $map = TwigRuntime::sourceMap($compiler->getEnvironment(), $this->getSourceContext());
            foreach (array_reverse($map['units']) as $unit) {
                if ($unit['kind'] === 'elseif' && $unit['line'] <= $line) {
                    $line = $unit['line'];
                    break;
                }
            }
        }
        $hit = '\\MarkoLens\\Coverage::hit($this->getTemplateName(), ' . $line . ')';
        if ($this->hasNode('condition')) {
            $compiler->raw("($hit && (")->subcompile($this->getNode('condition'))->raw('))');
        } else {
            $compiler->write("$hit;\n");
        }
    }
}
