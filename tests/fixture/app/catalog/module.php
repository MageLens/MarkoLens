<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\View\Twig\TwigEngineFactory;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\TwigFilter;

return [
    'boot' => static function (ContainerInterface $container, ConfigRepositoryInterface $config): void {
        if ($container->has(Environment::class)) {
            $container->bind(Environment::class, static function (ContainerInterface $container): Environment {
                $twig = $container->get(TwigEngineFactory::class)->create();
                $twig->addFilter(new TwigFilter('short_day', static fn (string $day) => substr($day, 0, 3)));
                return $twig;
            });
            if ($config->has('catalog.shared_engine') && $config->getBool('catalog.shared_engine')) {
                $container->instance(Environment::class, $container->get(Environment::class));
            }
        }

        if ($config->has('catalog.shared_view') && $config->getBool('catalog.shared_view')) {
            // Only the view is a singleton. Resolving the engine again creates a different instance.
            $container->singleton(ViewInterface::class);
            $container->get(ViewInterface::class)->renderToString('catalog::footer', ['shop' => 'Preview', 'days' => []]);
        }

        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $container->get(ViewInterface::class)->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
    },
];
