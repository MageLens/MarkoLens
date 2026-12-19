<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\TwigFilter;

return [
    'boot' => static function (ViewInterface $view, ContainerInterface $container): void {
        if ($container->has(Environment::class)) {
            $container->get(Environment::class)->addFilter(
                new TwigFilter('short_day', static fn (string $day) => substr($day, 0, 3)),
            );
        }

        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $view->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
    },
];
