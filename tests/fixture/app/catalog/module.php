<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use App\Catalog\LatteDispatch;
use Latte\Compiler\Nodes\TemplateNode;
use Latte\Engine;
use Latte\Extension;
use Latte\Loaders\FileLoader;
use Marko\Config\{ConfigRepository, ConfigRepositoryInterface};
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\{ModuleRepository, ModuleRepositoryInterface};
use Marko\View\{ModuleTemplateResolver, TemplateResolverInterface, ViewConfig};
use Marko\View\Latte\LatteEngineFactory;
use Marko\View\Latte\LatteView;
use Marko\View\Latte\ModuleLoader as LatteModuleLoader;
use Marko\View\Twig\TwigEngineFactory;
use Marko\View\Twig\ModuleLoader;
use Marko\View\Twig\TwigView;
use Marko\View\ViewDataMerger;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\Extension\StringLoaderExtension;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

// A manifest can build an engine before Marko wires its container.
$prebuilt = null;
if (isset($_GET['prebuilt'])) {
    $prebuilt = new Engine();
    $prebuilt->renderToString(__DIR__ . '/resources/views/partial.email.latte', ['label' => 'Preview']);
}

return [
    'boot' => static function (ContainerInterface $container, ConfigRepositoryInterface $config) use ($prebuilt): void {
        $mail = dirname(__DIR__, 2) . '/email';
        $factory = $config->has('catalog.view_factory') && $config->getBool('catalog.view_factory');
        $container->bind('catalog.email', static function (ContainerInterface $container) use ($mail, $factory): Environment|Engine {
            // The factory scenarios repurpose an engine after the container has returned it.
            if ($container->has(Environment::class)) {
                $loader = new FilesystemLoader($mail);
                if (!$factory) {
                    return new Environment($loader);
                }
                $twig = $container->get(Environment::class);
                $twig->setLoader($loader);
                return $twig;
            }
            $latte = $factory ? $container->get(Engine::class) : new Engine();
            return $latte->setLoader(new FileLoader($mail));
        });

        $twigFactory = static function (ContainerInterface $container): Environment {
            $twig = $container->get(TwigEngineFactory::class)->create();
            $twig->addFilter(new TwigFilter('short_day', static fn (string $day) => substr($day, 0, 3)));
            return $twig;
        };
        if ($factory) {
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
                $twig = $container->get(Environment::class);
                $chain = new ChainLoader([new FilesystemLoader($mail), new ChainLoader([$twig->getLoader()])]);
                $twig->setLoader($chain);
                $container->instance('catalog.loaders', $chain);
                $container->instance(Environment::class, $twig);
                $container->instance('catalog.email', $twig);
            }
        }

        if ($config->has('catalog.latte_case')) {
            LatteDispatch::boot($container, $config->getString('catalog.latte_case'), $prebuilt);
        }

        if ($config->has('catalog.alternate')) {
            $variant = $config->getString('catalog.alternate');
            $modules = $container->get(ModuleRepositoryInterface::class);
            $twig = $container->has(Environment::class);
            if (str_starts_with($variant, 'repository.')) {
                $modules = new ModuleRepository(array_filter($modules->all(), static fn ($m) => $m->name === 'original/catalog'));
                $views = new ViewConfig($config);
            } else {
                $views = new ViewConfig(new ConfigRepository(['view' => ['extension' => $twig ? '.email.twig' : '.email.latte']]));
            }
            $resolver = new ModuleTemplateResolver($modules, $views);
            $alternate = $twig ? $twigFactory($container) : $container->get(LatteEngineFactory::class)->create();
            $alternate->setLoader($twig ? new ModuleLoader($resolver) : new LatteModuleLoader($resolver));
            $container->instance('catalog.alternate', $alternate);
            if ($variant === 'email-same.twig') {
                $container->instance('catalog.message', $alternate->load('catalog::unused'));
            }
        }

        if ($config->has('catalog.restore_loader') && $config->getBool('catalog.restore_loader')) {
            // Save the original loader before the engine or view reaches the container.
            $engine = $container->has(Environment::class)
                ? $twigFactory($container)
                : $container->get(LatteEngineFactory::class)->create();
            $identity = $config->has('catalog.identity') ? $config->getString('catalog.identity') : '';
            if (str_starts_with($identity, 'inline-')) {
                $engine->addExtension(new StringLoaderExtension());
            }
            $container->instance('catalog.original', $engine->getLoader());
            $container->instance('catalog.page', $engine);
            $merger = $container->get(ViewDataMerger::class);
            $view = $engine instanceof Environment ? new TwigView($engine, $merger) : new LatteView($engine, $merger);
            $container->instance(ViewInterface::class, $view);
            if ($engine instanceof Environment && isset($_GET['invalidate'])) {
                $engine->removeCache('catalog::footer');
            }
            if ($config->has('catalog.retain_footer') && $config->getBool('catalog.retain_footer')) {
                if ($config->has('catalog.saved_import') && $config->getString('catalog.saved_import') === 'saved-filesystem.twig') {
                    $original = $engine->getLoader();
                    $file = $original->getCacheKey('catalog::footer');
                    $engine->setLoader(new FilesystemLoader(dirname($file), dirname(__DIR__, 2) . '/public'));
                    $engine->load(basename($file));
                    $engine->setLoader($original);
                }
                $container->instance('catalog.footer', $engine->load('catalog::footer'));
            }
            // Leave both loader orders cold until the HTTP server boots.
            $warm = $identity === '' && !$config->has('catalog.inline_order') && !$config->has('catalog.wrapper');
            $markoFirst = str_ends_with($identity, 'marko-first.twig')
                || ($config->has('catalog.wrapper') && $config->getString('catalog.wrapper') === 'wrapper-marko.twig');
            if ($warm || (PHP_SAPI !== 'cli' && $markoFirst)) {
                $view->renderToString('catalog::footer', ['shop' => 'Preview', 'days' => []]);
            }
            if ($engine instanceof Environment && isset($_GET['late'])) {
                // Only the controller will put the saved Marko loader back.
                $engine->setLoader(new ChainLoader([new FilesystemLoader($mail)]));
            }
        }

        if ($config->has('catalog.shared_view') && $config->getBool('catalog.shared_view')) {
            // Only the view is a singleton. Resolving the engine again creates a different instance.
            $container->singleton(ViewInterface::class);
            $container->get(ViewInterface::class)->renderToString('catalog::footer', ['shop' => 'Preview', 'days' => []]);
            $container->bind('catalog.preview', static function (ContainerInterface $container): Environment|Engine {
                if (!$container->has(Environment::class)) {
                    return $container->get(LatteEngineFactory::class)->create();
                }
                $preview = $container->get(TwigEngineFactory::class)->create();
                $preview->addFilter(new TwigFilter('preview_label', 'ucfirst'));
                $preview->addFunction(new TwigFunction('preview_message', 'trim'));
                $preview->addTest(new TwigTest('visible', 'is_string'));
                return $preview;
            });
        }

        if ($config->has('catalog.override_compile')) {
            $engine = new class extends Engine {
                private bool $delegate = true;

                public function compile(string $name): string
                {
                    if (isset($_GET['cached'])) {
                        throw new LogicException("Expected a cached template for $name");
                    }
                    if ($name === 'catalog::index') {
                        // Inspect the AST without generating PHP from it.
                        $node = $this->parse($this->getLoader()->getContent($name));
                        $this->applyPasses($node);
                    }
                    return parent::compile($name);
                }

                public function generate(TemplateNode $node, string $name): string
                {
                    if ($this->delegate && $name === 'catalog::index') {
                        $generator = clone $this;
                        $generator->delegate = false;
                        return $generator->generate($node, $name);
                    }
                    return parent::generate($node, $name);
                }
            };
            $engine->addExtension(new class extends Extension {
                public function getPasses(): array
                {
                    return ['copyTree' => self::order(static function (TemplateNode &$node): void {
                        $node = clone $node;
                        $node->head = clone $node->head;
                        $node->main = clone $node->main;
                    }, after: 'markolens')];
                }
            });
            $engine->setCacheDirectory(dirname(__DIR__, 2) . '/storage/override');
            $engine->setLoader(new LatteModuleLoader($container->get(TemplateResolverInterface::class)));
            $container->instance(ViewInterface::class, new LatteView($engine, $container->get(ViewDataMerger::class)));
        }

        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $container->get(ViewInterface::class)->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
        if ($config->has('catalog.compile_case')) {
            LatteDispatch::configureCompiler($container->get('catalog.page'), $config->getString('catalog.compile_case'));
        }
    },
];
