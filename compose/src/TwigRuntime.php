<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use ReflectionProperty;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Node\{BlockNode, BlockReferenceNode, ForNode, IfNode, ImportNode, IncludeNode, ModuleNode, Node, Nodes, PrintNode, SetNode};
use Twig\Node\Expression\{AbstractExpression, BlockReferenceExpression, ConstantExpression, MacroReferenceExpression};
use Twig\Node\Expression\Variable\MacroVariable;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Parser;
use Twig\Token;

require __DIR__ . '/TwigIncludeCalls.php';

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
    private ?string $path = null;

    // Called at the first project file compilation, after the application has had
    // its normal opportunity to register globals and extensions.
    public static function instrument(Environment $engine): void
    {
        TwigIncludeCalls::register($engine);
        $parser = new TwigSourcePositions($engine);
        // A previous render may have closed addNodeVisitor() already.
        (new ReflectionProperty(Parser::class, 'visitors'))->setValue($parser, [...$engine->getNodeVisitors(), new self()]);
        $engine->setParser($parser);
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        // Each included template gets its own source, even inside an inline template.
        if ($node instanceof ModuleNode) {
            $this->path = Coverage::projectPath($node->getSourceContext()->getPath());
        }
        if ($this->path === null) {
            return $node;
        }
        // Twig can revisit a shared argument list under ??. Revisit the
        // original call so leaveNode replaces its probe instead of nesting it.
        if ($node instanceof TwigProbe && $node->hasAttribute('include')) {
            return $node->getNode('expression');
        }
        if ($node instanceof IfNode) {
            // Twig alternates condition and body nodes. A probe inside the condition
            // runs even when it is false, but only if execution reaches that test.
            $tests = $node->getNode('tests');
            $line = $node->getTemplateLine();
            for ($i = 0; $i < count($tests); $i += 2) {
                $condition = $tests->getNode((string) $i);
                $tests->setNode((string) $i, new TwigProbe(['expression' => $condition], ['path' => $this->path], $line));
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
        // Inline callers need execution scopes and aliases for file-backed
        // macros, but have no source of their own in the inventory.
        if ($node instanceof ModuleNode) {
            // These Twig extension points bracket the body and its parent display.
            $node->setNode('display_start', new Nodes([
                new TwigScopeBoundary([], ['enter' => true]), $node->getNode('display_start'),
            ]));
            $node->setNode('display_end', new Nodes([
                $node->getNode('display_end'), new TwigScopeBoundary([], ['enter' => false]),
            ]));
            return $node;
        }
        if ($node instanceof ImportNode) {
            return new TwigImport(['import' => $node], [], $node->getTemplateLine());
        }
        // The null test and the result of ?? share the same macro expression.
        if ($node instanceof MacroReferenceExpression && !$node->isDefinedTestEnabled()
            && $node->getNode('template') instanceof MacroVariable) {
            $node->setNode('template', new TwigMacroReceiver(['variable' => $node->getNode('template')]));
            return $node;
        }
        if ($node instanceof BlockReferenceExpression && !$node->hasNode('template') && !$node->isDefinedTestEnabled()
            && !$node->getNode('name') instanceof TwigBlockName) {
            $node->setNode('name', new TwigBlockName(['name' => $node->getNode('name')]));
            return $node;
        }
        if ($node instanceof BlockReferenceNode) {
            // A block declaration also dispatches the block at its definition.
            return new Nodes([new TwigBlockName([], ['name' => $node->getAttribute('name')]), $node], $node->getTemplateLine());
        }
        if ($node instanceof BlockNode) {
            // Blocks have their own entry points, independent of doDisplay().
            $node->setNode('body', new Nodes([
                new TwigScopeBoundary([], ['enter' => true, 'block' => $node->getAttribute('name')]),
                $node->getNode('body'),
                new TwigScopeBoundary([], ['enter' => false]),
            ], $node->getNode('body')->getTemplateLine()));
            return $node;
        }
        if ($this->path === null) {
            return $node;
        }
        if ($node->hasAttribute('markolens_include_line')) {
            return new TwigProbe(['expression' => $node], ['path' => $this->path, 'include' => true],
                $node->getAttribute('markolens_include_line'));
        }
        if ($node instanceof SetNode && $node->getNode('values')->hasAttribute('markolens_print_line')) {
            $line = $node->getNode('values')->getAttribute('markolens_print_line');
        } elseif (($node instanceof PrintNode && !$node->hasAttribute('markolens_generated'))
            || $node instanceof ForNode || $node instanceof IncludeNode) {
            $line = $node->getTemplateLine();
        } else {
            return $node;
        }

        return new Nodes([new TwigProbe([], ['path' => $this->path], $line), $node], $line);
    }

    public function getPriority(): int
    {
        return 10;
    }
}

#[YieldReady]
final class TwigImport extends Node
{
    public function compile(Compiler $compiler): void
    {
        $import = $this->getNode('import');
        $assignment = $import->getNode('var');
        $alias = $assignment->getNode('var')->getName($compiler);
        $compiler->write('\\MarkoLens\\TwigExecution::of($this)->importing(')->string($alias)
            ->raw(', ')->repr($assignment->getAttribute('global'))->raw(', $this->env);' . "\n")
            ->write("try {\n")->indent()->subcompile($import)->outdent()
            ->write("} finally {\n")->indent()
            ->write("\\MarkoLens\\TwigExecution::of(\$this)->importing(null);\n")
            ->outdent()->write("}\n");
    }
}

#[YieldReady]
final class TwigMacroReceiver extends AbstractExpression
{
    public function compile(Compiler $compiler): void
    {
        $variable = $this->getNode('variable');
        $compiler->raw('\\MarkoLens\\TwigExecution::of($this)->macro(')->string($variable->getName($compiler))
            ->raw(', ')->subcompile($variable)->raw(')');
    }
}

#[YieldReady]
final class TwigBlockName extends AbstractExpression
{
    public function compile(Compiler $compiler): void
    {
        if ($this->hasAttribute('name')) {
            $compiler->write('\\MarkoLens\\TwigExecution::of($this)->localBlock(')
                ->string($this->getAttribute('name'))->raw(");\n");
            return;
        }
        $compiler->raw('\\MarkoLens\\TwigExecution::of($this)->localBlock(')
            ->subcompile($this->getNode('name'))->raw(')');
    }
}

#[YieldReady]
final class TwigScopeBoundary extends Node
{
    public function compile(Compiler $compiler): void
    {
        if ($this->getAttribute('enter')) {
            $compiler->write('\\MarkoLens\\TwigExecution::of($this)->enter($this->env');
            if ($this->hasAttribute('block')) {
                $compiler->raw(', ')->string($this->getAttribute('block'));
            }
            $compiler->raw(");\n")->write("try {\n")->indent();
        } else {
            $compiler->outdent()->write("} finally {\n")->indent()
                ->write("\\MarkoLens\\TwigExecution::of(\$this)->leave();\n")
                ->outdent()->write("}\n");
        }
    }
}

#[YieldReady]
final class TwigProbe extends AbstractExpression
{
    public function compile(Compiler $compiler): void
    {
        $line = $this->getTemplateLine();
        $hit = '\\MarkoLens\\TwigExecution::of($this)->hit($this->env, ' . var_export($this->getAttribute('path'), true) . ', ' . $line . ')';
        if ($this->hasNode('expression')) {
            // The probe always returns true. Preserve the expression's value and evaluation order.
            $compiler->raw("($hit ? (")->subcompile($this->getNode('expression'))->raw(') : null)');
        } else {
            $compiler->write("$hit;\n");
        }
    }
}
