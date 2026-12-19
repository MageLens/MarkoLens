<?php

declare(strict_types=1);

namespace MarkoLens;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Node\{ForNode, IfNode, IncludeNode, Node, Nodes, PrintNode, SetNode};
use Twig\Node\Expression\ConstantExpression;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Parser;
use Twig\Token;

// Keep the opening delimiters used by TwigCodeCoverage before Twig drops them.
final class TwigSourcePositions extends Parser
{
    public function getCurrentToken(): Token
    {
        $token = parent::getCurrentToken();
        if ($token->test(Token::NAME_TYPE, ['if', 'for', 'include', 'embed', 'block'])) {
            $start = $this->getStream()->look(-1);
            // Tag parsers use the keyword line. Two keywords can share a line
            // even when their opening delimiters are on different lines.
            if ($start->test(Token::BLOCK_START_TYPE) && $start->getLine() !== $token->getLine()) {
                return new Token(Token::NAME_TYPE, $token->getValue(), $start->getLine(), $token->getOffset());
            }
        }
        return $token;
    }

    public function subparse($test, bool $dropNeedle = false): Node
    {
        $body = parent::subparse($test, $dropNeedle);
        // Twig consumes elseif itself after the preceding branch returns.
        if ($this->getStream()->test(Token::NAME_TYPE, 'elseif')) {
            $body->setAttribute('markolens_elseif_line', $this->getStream()->look(-1)->getLine());
        }
        // SetNode folds a lone constant print before visitors run. Keep its position
        // on the surviving expression to distinguish it from captured plain text.
        if ($body instanceof PrintNode && $body->getNode('expr') instanceof ConstantExpression) {
            $body->getNode('expr')->setAttribute('markolens_print_line', $body->getTemplateLine());
        }
        return $body;
    }
}

final class TwigRuntime implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof IfNode) {
            // Twig alternates condition and body nodes. A probe inside the condition
            // runs even when it is false, but only if execution reaches that test.
            $tests = $node->getNode('tests');
            $line = $node->getTemplateLine();
            for ($i = 0; $i < count($tests); $i += 2) {
                $condition = $tests->getNode((string) $i);
                $tests->setNode((string) $i, new TwigProbe(['condition' => $condition], [], $line));
                $body = $tests->getNode((string) ($i + 1));
                if (!$body->hasAttribute('markolens_elseif_line')) {
                    break;
                }
                $line = $body->getAttribute('markolens_elseif_line');
            }
        } elseif ($node->getNodeTag() === 'apply') {
            // The direct print flushes the filtered buffer. Its body contains the
            // actual source expressions, which may even share the same line.
            foreach ($node as $child) {
                if ($child instanceof PrintNode) {
                    $child->setAttribute('markolens_generated', true);
                }
            }
        }
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof SetNode && $node->getNode('values')->hasAttribute('markolens_print_line')) {
            $line = $node->getNode('values')->getAttribute('markolens_print_line');
        } elseif (($node instanceof PrintNode && !$node->hasAttribute('markolens_generated'))
            || $node instanceof ForNode || $node instanceof IncludeNode) {
            $line = $node->getTemplateLine();
        } else {
            return $node;
        }

        return new Nodes([new TwigProbe([], [], $line), $node], $line);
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
        $hit = '\\MarkoLens\\Coverage::hit($this->getTemplateName(), ' . $line . ')';
        if ($this->hasNode('condition')) {
            $compiler->raw("($hit && (")->subcompile($this->getNode('condition'))->raw('))');
        } else {
            $compiler->write("$hit;\n");
        }
    }
}
