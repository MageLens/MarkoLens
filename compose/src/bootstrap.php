<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Latte\Engine;
use Marko\Core\Application;
use Marko\View\Latte\ModuleLoader as LatteModuleLoader;
use MarkoLens\{EngineCoverage, LatteCoverage, LatteCoverageLoader};
use Twig\Environment;

$root = getcwd();
require $root . '/vendor/autoload.php';
require __DIR__ . '/Coverage.php';
require __DIR__ . '/EngineCoverage.php';

$coverage = new EngineCoverage();
$app = new Application($root . '/vendor', $root . '/modules', $root . '/app');
$app->initialize(useDiscoveryCache: false, configure: $coverage->configure(...));

if ($coverage->engineClass === Environment::class) {
    $loader = new ClassLoader();
    $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
    $loader->register(prepend: true);
} else {
    require __DIR__ . '/LatteCoverage.php';
    // Prebuilt services registered with instance() bypass createProxy, including named bindings.
    foreach ($app->container->resolvedInstances() as $instance) {
        $coverage->observe($instance);
    }
    $cache = $root . '/storage/markolens/compiled';
    $coverage->start(static function (Engine $engine) use ($cache): void {
        $loader = $engine->getLoader();
        if (!$loader instanceof LatteModuleLoader) {
            return;
        }
        $engine->setLoader(new LatteCoverageLoader($loader));
        $engine->setCacheDirectory($cache);
        $engine->addExtension(new LatteCoverage());
    });
}

return [$app, $coverage];
