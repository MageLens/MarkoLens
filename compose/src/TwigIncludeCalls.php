<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Twig\Environment;
use Twig\ExpressionParser\{AbstractExpressionParser, InfixAssociativity, InfixExpressionParserInterface};
use Twig\Node\Expression\{AbstractExpression, FunctionExpression};
use Twig\Parser;
use Twig\Source;
use Twig\Token;
use WeakMap;

// TwigCodeCoverage recognizes include(...), but a callable can also be grouped
// as (include)(...). Let Twig resolve the function before we record its location.
final class TwigIncludeCalls extends AbstractExpressionParser implements InfixExpressionParserInterface
{
    /** @var WeakMap<Source, array<int, int>> */
    private WeakMap $lines;

    private function __construct(private InfixExpressionParserInterface $calls)
    {
        $this->lines = new WeakMap();
    }

    public static function register(Environment $engine): self
    {
        $parsers = $engine->getExpressionParsers();
        $calls = $parsers->getByName(InfixExpressionParserInterface::class, '(');
        if (!$calls instanceof self) {
            $calls = new self($calls);
            $parsers->add([$calls]);
        }
        return $calls;
    }

    public function parse(Parser $parser, AbstractExpression $left, Token $token): AbstractExpression
    {
        $call = $this->calls->parse($parser, $left, $token);
        if ($call instanceof FunctionExpression && in_array($call->getAttribute('name'), ['include', 'sw_include'], true)) {
            // The name and the opening parenthesis can be on different lines.
            $line = $left->getTemplateLine();
            $call->setAttribute('markolens_include_line', $line);
            $source = $parser->getStream()->getSourceContext();
            $this->lines[$source] ??= [];
            $this->lines[$source][$line] = 0;
        }
        return $call;
    }

    public function linesFor(Source $source): array
    {
        return $this->lines[$source] ?? [];
    }

    public function getName(): string
    {
        return '(';
    }

    public function getPrecedence(): int
    {
        return $this->calls->getPrecedence();
    }

    public function getAssociativity(): InfixAssociativity
    {
        return $this->calls->getAssociativity();
    }
}
