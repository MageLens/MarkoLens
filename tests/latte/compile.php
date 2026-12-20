<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use Latte\Compiler\Nodes\TemplateNode;
use Latte\Engine;
use Marko\View\Latte\ModuleLoader;
use Marko\View\TemplateResolverInterface;
use MarkoLens\LatteCoverage;

[$app] = require '/opt/markolens/bootstrap.php';
$engine = new class extends Engine {
    private bool $nested = false;

    public function compile(string $name): string
    {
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
};
$engine->setLoader(new ModuleLoader($app->container->get(TemplateResolverInterface::class)));

$path = 'app/catalog/resources/views/partial.latte';
try {
    LatteCoverage::linesFor($engine, 'catalog::unused', $path);
    throw new LogicException('Inventory accepted a different source');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'different source for catalog::unused')) {
        throw $error;
    }
}
if (LatteCoverage::linesFor($engine, 'catalog::partial', $path) !== [1 => 0]) {
    throw new LogicException('Inventory included lines from the discarded compile');
}
$app->shutdown();
