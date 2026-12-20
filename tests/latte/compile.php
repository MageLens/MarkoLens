<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use Latte\Compiler\Nodes\{FragmentNode, TemplateNode, TextNode};
use Latte\Engine;
use Marko\View\Latte\ModuleLoader;
use Marko\View\TemplateResolverInterface;
use MarkoLens\LatteCoverage;

[$app] = require '/opt/markolens/bootstrap.php';
$engine = new class extends Engine {
    private bool $nested = false;

    public function compile(string $name): string
    {
        if ($name === 'catalog::footer' || $name === 'catalog::unused') {
            $node = $this->parse($this->getLoader()->getContent($name));
            $this->applyPasses($node);
            // Only the unused template generates PHP from the inspected tree.
            return $name === 'catalog::unused'
                ? $this->generate($node, $name)
                : parent::compile('original/catalog::footer');
        }
        if ($this->nested) {
            return parent::compile($name);
        }
        // The returned compile is neither the first nor the last for this name.
        $this->preview($name);
        $code = parent::compile($name);
        $this->preview($name);
        return $code;
    }

    private function preview(string $name): void
    {
        $this->nested = true;
        try {
            $this->compile($name);
        } finally {
            $this->nested = false;
        }
    }

    public function parse(string $template): TemplateNode
    {
        return parent::parse($this->nested ? "\n" . $template : $template);
    }

    public function generate(TemplateNode $node, string $name): string
    {
        if ($name === 'catalog::partial') {
            // Both the chosen partial and the shifted previews use separate generators.
            return (new Engine())->setLoader($this->getLoader())->generate($node, $name);
        }
        if ($name === 'catalog::index') {
            // Discard the dynamic version and return a static replacement.
            parent::generate($node, $name);
            $node = clone $node;
            $node->main = new FragmentNode([new TextNode('Static page')]);
        }
        return parent::generate($node, $name);
    }
};
$engine->setLoader(new ModuleLoader($app->container->get(TemplateResolverInterface::class)));

$views = 'app/catalog/resources/views';
foreach (['catalog::unused' => 'partial.latte', 'catalog::footer' => 'footer.latte'] as $name => $file) {
    try {
        LatteCoverage::linesFor($engine, $name, "$views/$file");
        throw new LogicException("Inventory accepted a different source for $name");
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), "different source for $name")) {
            throw $error;
        }
    }
}
if (LatteCoverage::linesFor($engine, 'catalog::partial', "$views/partial.latte") !== [1 => 0]) {
    throw new LogicException('Expected only line 1 from the delegated partial');
}
if (LatteCoverage::linesFor($engine, 'catalog::unused', "$views/unused.latte") !== [6 => 0]) {
    throw new LogicException('Inventory lost the tree generated directly by the override');
}
if (LatteCoverage::linesFor($engine, 'catalog::index', "$views/index.latte") !== []) {
    throw new LogicException('The static replacement inherited probes from the discarded tree');
}
$app->shutdown();
