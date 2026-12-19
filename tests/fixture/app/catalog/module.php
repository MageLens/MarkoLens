<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\View\Twig\TwigEngineFactory;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\TwigFilter;

return [
    'boot' => static function (ContainerInterface $container): void {
        if ($container->has(Environment::class)) {
            $twig = $container->get(TwigEngineFactory::class)->create();
            $twig->addFilter(
                new TwigFilter('short_day', static fn (string $day) => substr($day, 0, 3)),
            );
            $container->instance(Environment::class, $twig);
            // A request can reuse a template already loaded by the application during boot.
            $twig->render('catalog::footer', ['shop' => 'Preview', 'days' => []]);
        }

        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $container->get(ViewInterface::class)->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
    },
];
