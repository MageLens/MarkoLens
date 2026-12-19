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
use Marko\View\Twig\ModuleLoader as TwigModuleLoader;
use MarkoLens\{EngineCoverage, LatteCoverage, TwigRuntime};
use Twig\Environment;

$root = getcwd();
require $root . '/vendor/autoload.php';
require __DIR__ . '/Coverage.php';
require __DIR__ . '/EngineCoverage.php';

$coverage = new EngineCoverage();
$app = new Application($root . '/vendor', $root . '/modules', $root . '/app');
$app->initialize(useDiscoveryCache: false, configure: $coverage->configure(...));

$container = $app->container;
$cache = $root . '/storage/markolens/compiled';
// Only Marko's module loaders produce names the template resolver can map to files.
if ($coverage->engineClass === Environment::class) {
    $loader = new ClassLoader();
    $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
    $loader->register(prepend: true);
    require __DIR__ . '/TwigRuntime.php';
    $instrument = static function (Environment $engine) use ($cache): void {
        if ($engine->getLoader() instanceof TwigModuleLoader) {
            TwigRuntime::instrument($engine, $cache);
        }
    };
} else {
    require __DIR__ . '/LatteCoverage.php';
    $instrument = static function (Engine $engine) use ($cache): void {
        if (!$engine->getLoader() instanceof LatteModuleLoader) {
            return;
        }
        $engine->setCacheDirectory($cache);
        $engine->addExtension(new LatteCoverage());
    };
}

// Prebuilt services registered with instance() bypass createProxy, including named bindings.
foreach ($container->resolvedInstances() as $instance) {
    $coverage->observe($instance);
}
$coverage->start($instrument);

return [$app, $coverage];
