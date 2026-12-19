<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Latte\Engine;
use Marko\Core\Application;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ModuleRepositoryInterface;
use MarkoLens\{LatteCoverage, TwigSourcePositions, TwigRuntime};
use Twig\Environment;

$root = getcwd();
require $root . '/vendor/autoload.php';
require __DIR__ . '/Coverage.php';

$app = new Application($root . '/vendor', $root . '/modules', $root . '/app');
$app->initialize(useDiscoveryCache: false, configure: static function (ContainerInterface $container) use (&$engine): void {
    // Marko's driver module selects the engine. The configured suffix only affects resolution.
    $modules = array_column($container->get(ModuleRepositoryInterface::class)->all(), 'name');
    $cache = getcwd() . '/storage/markolens/compiled';
    if (in_array('marko/view-twig', $modules, true)) {
        $loader = new ClassLoader();
        $loader->addPsr4('MageLens\\TwigCodeCoverage\\', __DIR__ . '/twig-code-coverage');
        $loader->register(prepend: true);
        require __DIR__ . '/TwigRuntime.php';
        $engine = $container->get(Environment::class);
        $engine->setCache($cache);
        $engine->addNodeVisitor(new TwigRuntime());
        // Constructing Twig's parser freezes extensions. Let modules add filters until first use.
        $engine->setParser((new ReflectionClass(TwigSourcePositions::class))->newLazyProxy(
            static fn () => new TwigSourcePositions($engine),
        ));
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
});

return [$app, $engine];
