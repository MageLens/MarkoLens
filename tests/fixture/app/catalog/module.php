<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\View\Latte\LatteEngineFactory;
use Marko\View\Latte\LatteView;
use Marko\View\Twig\TwigEngineFactory;
use Marko\View\Twig\TwigView;
use Marko\View\ViewDataMerger;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\TwigFilter;

return [
    'boot' => static function (ContainerInterface $container, ConfigRepositoryInterface $config): void {
        $twigFactory = static function (ContainerInterface $container): Environment {
            $twig = $container->get(TwigEngineFactory::class)->create();
            $twig->addFilter(new TwigFilter('short_day', static fn (string $day) => substr($day, 0, 3)));
            return $twig;
        };
        if ($config->has('catalog.view_factory') && $config->getBool('catalog.view_factory')) {
            // Only the view's private engine has short_day. The default engine has no custom filter.
            $container->bind(ViewInterface::class, static function (ContainerInterface $container) use ($twigFactory): ViewInterface {
                $merger = $container->get(ViewDataMerger::class);
                return $container->has(Environment::class)
                    ? new TwigView($twigFactory($container), $merger)
                    : new LatteView($container->get(LatteEngineFactory::class)->create(), $merger);
            });
        } elseif ($container->has(Environment::class)) {
            $container->bind(Environment::class, $twigFactory);
            if ($config->has('catalog.shared_engine') && $config->getBool('catalog.shared_engine')) {
                $container->instance(Environment::class, $container->get(Environment::class));
            }
        }

        if ($config->has('catalog.shared_view') && $config->getBool('catalog.shared_view')) {
            // Only the view is a singleton. Resolving the engine again creates a different instance.
            $container->singleton(ViewInterface::class);
            $container->get(ViewInterface::class)->renderToString('catalog::footer', ['shop' => 'Preview', 'days' => []]);
            $factory = $container->has(Environment::class) ? TwigEngineFactory::class : LatteEngineFactory::class;
            $container->bind('catalog.preview', static fn (ContainerInterface $container) => $container->get($factory)->create());
        }

        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $container->get(ViewInterface::class)->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
    },
];
