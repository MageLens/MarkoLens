<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Latte\Engine;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\View\Latte\LatteView;
use Marko\View\Twig\TwigView;
use Marko\View\ViewInterface;
use ReflectionProperty;
use RuntimeException;
use Twig\Environment;

final class EngineCoverage
{
    public readonly string $engineClass;
    private readonly string $viewClass;

    public function __construct()
    {
        // A module manifest can use Latte before Marko calls configure().
        // OpenTelemetry must observe these methods from their first call.
        if (class_exists(Engine::class)) {
            require_once __DIR__ . '/LatteCoverage.php';
            LatteCoverage::register();
        }
    }

    public function configure(Container $container): void
    {
        $modules = array_column($container->get(ModuleRepositoryInterface::class)->all(), 'name');
        [$this->engineClass, $this->viewClass] = match (true) {
            in_array('marko/view-twig', $modules, true) => [Environment::class, TwigView::class],
            in_array('marko/view-latte', $modules, true) => [Engine::class, LatteView::class],
            default => throw new RuntimeException('Install marko/view-twig or marko/view-latte for template coverage.'),
        };
        if ($this->engineClass === Environment::class) {
            require_once __DIR__ . '/TwigLoaderHooks.php';
            require_once __DIR__ . '/TwigRuntime.php';
            TwigLoaderHooks::register();
        }
    }

    // View factories can configure their own engine without resolving it as a service.
    public function engineFor(object $service): Environment|Engine|null
    {
        if ($service instanceof $this->engineClass) {
            return $service;
        }
        if ($service instanceof ViewInterface && $service instanceof PluginInterceptedInterface) {
            $service = $service->getPluginTarget();
        }
        if ($service instanceof $this->viewClass) {
            return (new ReflectionProperty($this->viewClass, 'engine'))->getValue($service);
        }
        return null;
    }
}
