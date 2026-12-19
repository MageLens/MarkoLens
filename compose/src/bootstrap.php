<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Latte\Engine;
use Marko\Core\Application;
use Marko\View\Latte\LatteView;
use Marko\View\Twig\TwigView;
use Marko\View\ViewInterface;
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
// A shared view may already own a transient engine. Leave the other bindings
// alone in that case, including any separate engine registered by the app.
$view = $container->resolvedInstances()[ViewInterface::class] ?? null;
if (in_array('marko/view-twig', $modules, true)) {
    $loader = new ClassLoader();
    $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
    $loader->register(prepend: true);
    require __DIR__ . '/TwigRuntime.php';
    if ($view instanceof TwigView) {
        $engine = (new ReflectionProperty(TwigView::class, 'engine'))->getValue($view);
    } else {
        $engine = $container->get(Environment::class);
        $container->instance(Environment::class, $engine);
    }
    TwigRuntime::instrument($engine, $cache);
} elseif (in_array('marko/view-latte', $modules, true)) {
    require __DIR__ . '/LatteCoverage.php';
    if ($view instanceof LatteView) {
        $engine = (new ReflectionProperty(LatteView::class, 'engine'))->getValue($view);
    } else {
        $engine = $container->get(Engine::class);
        $container->instance(Engine::class, $engine);
    }
    $engine->setCacheDirectory($cache);
    $engine->addExtension(new LatteCoverage());
} else {
    throw new RuntimeException('Install marko/view-twig or marko/view-latte for template coverage.');
}

return [$app, $engine];
