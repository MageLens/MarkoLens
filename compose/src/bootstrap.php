<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Latte\Engine;
use Marko\Core\Application;
use Marko\View\Latte\LatteView;
use Marko\View\Twig\TwigView;
use Marko\View\ViewInterface;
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
$engineClass = $coverage->engineClass;
$cache = $root . '/storage/markolens/compiled';
if ($engineClass === Environment::class) {
    $loader = new ClassLoader();
    $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
    $loader->register(prepend: true);
    require __DIR__ . '/TwigRuntime.php';
    $viewClass = TwigView::class;
    $instrument = static fn (Environment $engine) => TwigRuntime::instrument($engine, $cache);
} else {
    require __DIR__ . '/LatteCoverage.php';
    $viewClass = LatteView::class;
    $instrument = static function (Engine $engine) use ($cache): void {
        $engine->setCacheDirectory($cache);
        $engine->addExtension(new LatteCoverage());
    };
}

// instance() registrations bypass createProxy. A prebuilt view can own a
// different engine from the one registered directly with the container.
$instances = $container->resolvedInstances();
$view = $instances[ViewInterface::class] ?? null;
$viewEngine = null;
if ($view instanceof $viewClass) {
    $viewEngine = (new ReflectionProperty($viewClass, 'engine'))->getValue($view);
    $coverage->observe($viewEngine);
}
if (isset($instances[$engineClass])) {
    $coverage->observe($instances[$engineClass]);
}
$coverage->start($instrument);

// Inventory needs a parser. HTTP requests only resolve what the application asks for.
return [$app, static fn () => $viewEngine ?? $container->get($engineClass)];
