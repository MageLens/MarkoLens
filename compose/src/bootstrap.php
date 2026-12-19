<?php

declare(strict_types=1);

use Latte\Engine;
use Marko\Core\Application;
use Marko\Core\Container\ContainerInterface;
use Marko\View\ViewConfig;
use MarkoLens\{LatteCoverage, TwigCoverage};
use Twig\Environment;

$root = getcwd();
require $root . '/vendor/autoload.php';
require __DIR__ . '/Coverage.php';

$app = new Application($root . '/vendor', $root . '/modules', $root . '/app');
$app->initialize(useDiscoveryCache: false, configure: static function (ContainerInterface $container): void {
    // Keep Marko's module loader, escaping, slots and template functions.
    $extension = $container->get(ViewConfig::class)->extension();
    if ($extension === '.twig') {
        require __DIR__ . '/TwigCoverage.php';
        $engine = $container->get(Environment::class);
        $engine->setCache(getcwd() . "/storage/markolens/compiled");
        $engine->addNodeVisitor(new TwigCoverage());
        $container->instance(Environment::class, $engine);
    } elseif ($extension === '.latte') {
        require __DIR__ . '/LatteCoverage.php';
        $engine = $container->get(Engine::class);
        $engine->setCacheDirectory(getcwd() . "/storage/markolens/compiled");
        $engine->addExtension(new LatteCoverage());
        $container->instance(Engine::class, $engine);
    } else {
        throw new RuntimeException("Unsupported Marko view extension: $extension");
    }
});

return $app;
