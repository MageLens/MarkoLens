<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Closure;
use Latte\Engine;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\View\Latte\LatteView;
use Marko\View\Twig\TwigView;
use Marko\View\ViewInterface;
use Override;
use ReflectionProperty;
use RuntimeException;
use Twig\Environment;
use WeakMap;

// Marko calls createProxy for both factory results and autowired dependencies.
// Delegate plugin handling, then observe the exact object the container returns.
final readonly class EngineInterceptor extends PluginInterceptor
{
    public function __construct(private PluginInterceptor $plugins, private EngineCoverage $coverage) {}

    #[Override]
    public function createProxy(string $originalId, string $resolvedId, object $target): object
    {
        $service = $this->plugins->createProxy($originalId, $resolvedId, $target);
        $this->coverage->observe($service);
        return $service;
    }
}

final class EngineCoverage
{
    public readonly string $engineClass;
    private readonly string $viewClass;

    /** @var WeakMap<Environment|Engine, true> */
    private WeakMap $engines;
    private ?Closure $instrument = null;

    public function __construct()
    {
        $this->engines = new WeakMap();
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
            return;
        }
        // Register before a boot callback can warm Latte's template classes.
        require_once __DIR__ . '/LatteCoverage.php';
        LatteCoverage::register();
        $container->setPluginInterceptor(new EngineInterceptor($container->get(PluginInterceptor::class), $this));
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

    public function observe(object $service): void
    {
        $engine = $this->engineFor($service);
        if ($engine === null || isset($this->engines[$engine])) {
            return;
        }
        $this->engines[$engine] = true;
        if ($this->instrument !== null) {
            ($this->instrument)($engine);
        }
    }

    // Instrument surviving Latte engines after boot and later resolutions on demand.
    public function start(Closure $instrument): void
    {
        $this->instrument = $instrument;
        foreach ($this->engines as $engine => $_) {
            $instrument($engine);
        }
    }
}
