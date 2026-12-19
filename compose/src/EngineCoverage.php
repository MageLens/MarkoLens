<?php

declare(strict_types=1);

namespace MarkoLens;

use Closure;
use Latte\Engine;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Override;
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
        if ($originalId === $this->coverage->engineClass) {
            $this->coverage->observe($service);
        }
        return $service;
    }
}

final class EngineCoverage
{
    public readonly string $engineClass;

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
        $this->engineClass = match (true) {
            in_array('marko/view-twig', $modules, true) => Environment::class,
            in_array('marko/view-latte', $modules, true) => Engine::class,
            default => throw new RuntimeException('Install marko/view-twig or marko/view-latte for template coverage.'),
        };
        $container->setPluginInterceptor(new EngineInterceptor($container->get(PluginInterceptor::class), $this));
    }

    public function observe(Environment|Engine $engine): void
    {
        if (isset($this->engines[$engine])) {
            return;
        }
        $this->engines[$engine] = true;
        if ($this->instrument !== null) {
            ($this->instrument)($engine);
        }
    }

    // Leave boot renders alone. Only engines still owned by the application
    // survive in the weak map, and later resolutions are instrumented on demand.
    public function start(Closure $instrument): void
    {
        $this->instrument = $instrument;
        foreach ($this->engines as $engine => $_) {
            $instrument($engine);
        }
    }
}
