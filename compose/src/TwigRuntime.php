<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\Twig\ModuleLoader;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Stringable;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Node\{ForNode, IfNode, IncludeNode, ModuleNode, Node, Nodes, PrintNode, SetNode};
use Twig\Node\Expression\{AbstractExpression, ConstantExpression};
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Parser;
use Twig\Token;
use WeakReference;

require __DIR__ . '/TwigCoverageLoader.php';
require __DIR__ . '/TwigIncludeCalls.php';

// Twig appends optionsHash to the loader key on every class lookup. A saved
// Marko loader bypasses our decorator and can return the very same path as a
// filesystem loader. Include the active loader in the signature before Twig
// can reuse a class compiled during boot or a filesystem preview.
final readonly class TwigTemplateSignature implements Stringable
{
    private WeakReference $engine;
    private string $options;

    public function __construct(Environment $engine)
    {
        $this->engine = WeakReference::create($engine);
        $this->options = (new ReflectionMethod(Environment::class, 'getOptionsHash'))->invoke($engine);
    }

    public function __toString(): string
    {
        $module = $this->engine->get()?->getLoader() instanceof ModuleLoader;
        return ($module ? ':markolens:module:' : ':markolens:') . $this->options;
    }
}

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
    private bool $measure = false;

    public static function instrument(Environment $engine, string $cache): void
    {
        $loader = TwigCoverageLoader::wrap($engine->getLoader());
        if ($loader === null) {
            return;
        }
        $engine->setCache($cache);
        if ($loader !== $engine->getLoader()) {
            $engine->setLoader($loader);
        }
        (new ReflectionProperty(Environment::class, 'optionsHash'))->setValue($engine, new TwigTemplateSignature($engine));
        // The parser constructor and getNodeVisitors() both freeze extensions.
        // Keep Twig open for controller globals until it actually needs to parse.
        $engine->setParser((new ReflectionClass(TwigSourcePositions::class))->newLazyProxy(static function () use ($engine) {
            TwigIncludeCalls::register($engine);
            $parser = new TwigSourcePositions($engine);
            // A boot render may have closed addNodeVisitor() already.
            (new ReflectionProperty(Parser::class, 'visitors'))->setValue($parser, [...$engine->getNodeVisitors(), new self()]);
            return $parser;
        }));
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        // Each included template gets its own source, even inside an inline template.
        if ($node instanceof ModuleNode) {
            $this->measure = $env->getLoader() instanceof ModuleLoader
                || TwigCoverageLoader::loaded($node->getSourceContext());
        }
        if (!$this->measure) {
            return $node;
        }
        if ($node instanceof IfNode) {
            // Twig alternates condition and body nodes. A probe inside the condition
            // runs even when it is false, but only if execution reaches that test.
            $tests = $node->getNode('tests');
            $line = $node->getTemplateLine();
            for ($i = 0; $i < count($tests); $i += 2) {
                $condition = $tests->getNode((string) $i);
                $tests->setNode((string) $i, new TwigProbe(['expression' => $condition], [], $line));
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
        if (!$this->measure) {
            return $node;
        }
        if ($node->hasAttribute('markolens_include_line')) {
            return new TwigProbe(['expression' => $node], [], $node->getAttribute('markolens_include_line'));
        }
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
final class TwigProbe extends AbstractExpression
{
    public function compile(Compiler $compiler): void
    {
        $line = $this->getTemplateLine();
        $hit = '\\MarkoLens\\Coverage::hit($this->getTemplateName(), ' . $line . ')';
        if ($this->hasNode('expression')) {
            // The probe always returns true. Preserve the expression's value and evaluation order.
            $compiler->raw("($hit ? (")->subcompile($this->getNode('expression'))->raw(') : null)');
        } else {
            $compiler->write("$hit;\n");
        }
    }
}
