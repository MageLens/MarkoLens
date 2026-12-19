<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Latte\Engine;
use Marko\Core\Application;
use MarkoLens\{LatteCoverage, TwigRuntime};
use Twig\Environment;

$root = getcwd();
require $root . '/vendor/autoload.php';
require __DIR__ . '/Coverage.php';

$app = new Application($root . '/vendor', $root . '/modules', $root . '/app');
$app->initialize(useDiscoveryCache: false);

// Boot callbacks can replace the driver's binding with their own configured instance.
$container = $app->container;
$modules = array_column($app->modules, 'name');
$cache = $root . '/storage/markolens/compiled';
if (in_array('marko/view-twig', $modules, true)) {
    $loader = new ClassLoader();
    $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
    $loader->register(prepend: true);
    require __DIR__ . '/TwigRuntime.php';
    $engine = $container->get(Environment::class);
    TwigRuntime::instrument($engine, $cache);
    // Marko's default binding creates a new environment on every lookup.
    $container->instance(Environment::class, $engine);
} elseif (in_array('marko/view-latte', $modules, true)) {
    require __DIR__ . '/LatteCoverage.php';
    $engine = $container->get(Engine::class);
    $engine->setCacheDirectory($cache);
    $engine->addExtension(new LatteCoverage());
    $container->instance(Engine::class, $engine);
} else {
    throw new RuntimeException('Install marko/view-twig or marko/view-latte for template coverage.');
}

return [$app, $engine];
