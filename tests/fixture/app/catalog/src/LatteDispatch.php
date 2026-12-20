<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace App\Catalog;

use Latte\{CompileException, Engine, Extension};
use Latte\Loaders\FileLoader;
use Latte\Runtime\Template;
use LogicException;
use Marko\Config\ConfigRepository;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\View\{ModuleTemplateResolver, TemplateResolverInterface, ViewConfig};
use Marko\View\Latte\ModuleLoader;

final class LatteDispatch
{
    private const NAME = 'catalog::partial';
    private const DATA = ['label' => 'Open today'];

    public static function configureCompiler(Engine $engine, string $scenario): void
    {
        if ($scenario === 'inventory.latte') {
            $engine->addFunction('catalogTitle', static fn (string $title) => trim($title));
            $engine->addFilter('catalogLabel', static fn (string $label) => trim($label));
            $preview = new FileLoader();
            $engine->setLoader($preview);
            if (PHP_SAPI === 'cli') {
                register_shutdown_function(static function () use ($engine, $preview): void {
                    if ($engine->getLoader() !== $preview) {
                        throw new LogicException('Inventory changed the shared engine loader');
                    }
                });
            }
            return;
        }

        $engine->addExtension(new class extends Extension {
            private bool $nested = false;
            private bool $fail = false;

            public function beforeCompile(Engine $engine): void
            {
                if ($this->fail) {
                    throw new LogicException('Nested compile failed');
                }
                if ($this->nested || !$engine->getLoader() instanceof ModuleLoader) {
                    return;
                }
                $this->nested = true;
                try {
                    (new Engine())->setLoader($engine->getLoader())->compile('catalog::unused');
                    $this->fail = true;
                    try {
                        $engine->compile('catalog::unused');
                        throw new LogicException('Expected a failed nested compile');
                    } catch (CompileException $error) {
                        if ($error->getPrevious()?->getMessage() !== 'Nested compile failed') {
                            throw $error;
                        }
                    } finally {
                        $this->fail = false;
                    }
                    $engine->compile('catalog::unused');
                } finally {
                    $this->nested = false;
                }
            }
        });
    }

    public static function boot(ContainerInterface $container, string $scenario, ?Engine $prebuilt): void
    {
        $resolver = new ModuleTemplateResolver(
            $container->get(ModuleRepositoryInterface::class),
            new ViewConfig(new ConfigRepository(['view' => ['extension' => '.email.latte']])),
        );
        $container->instance('catalog.emailResolver', $resolver);
        if ($scenario !== 'boot.latte') {
            return;
        }

        $engine = $container->get(Engine::class);
        $engine->renderToString('catalog::unused', ['notice' => 'Boot only']);
        $template = $engine->createTemplate(self::NAME, self::DATA);
        self::render($template);
        $container->instance('catalog.partial', $template);

        // This engine compiles and retains the other file before the container sees it.
        $email = $prebuilt ?? new Engine();
        $email->setCacheDirectory(dirname(__DIR__, 3) . '/storage/email');
        $email->warmupCache($resolver->resolve(self::NAME));
        $email->setLoader(new ModuleLoader($resolver));
        $email->warmupCache(self::NAME);
        $container->instance('catalog.emailPartial', $email->createTemplate(self::NAME, self::DATA));
        $container->instance('catalog.emailEngine', $email);
    }

    public static function partial(ContainerInterface $container, string $scenario): string
    {
        if ($scenario === 'boot.latte') {
            $template = $container->get('catalog.partial');
            $email = $container->get('catalog.emailPartial');
            $container->get('catalog.emailEngine')->setLoader(new FileLoader());
            $message = self::render(isset($_GET['clone']) ? clone $email : $email);
            $partial = self::render(isset($_GET['clone']) ? clone $template : $template);
        } else {
            $engine = $container->get(Engine::class);
            $resolver = $container->get(TemplateResolverInterface::class);
            $alternate = $container->get('catalog.emailResolver');
            if ($scenario === 'cache-file.latte') {
                return self::cacheFile($engine);
            }
            if (in_array($scenario, ['cache-page.latte', 'cache-email.latte', 'cache-same.latte'], true)) {
                $mail = isset($_GET['mail']);
                $directory = dirname(__DIR__, 3) . '/storage/' . (isset($_GET['reverse']) ? 'reverse-' : '')
                    . ($mail ? 'email' : 'page');
                $engine->setCacheDirectory($directory)->setAutoRefresh($scenario === 'cache-same.latte');
                $loader = new class ($mail ? $alternate : $resolver) extends ModuleLoader {
                    public function getUniqueId(string $name): string
                    {
                        return hash('sha256', $name);
                    }
                };
                return $engine->setLoader($loader)->renderToString(self::NAME, self::DATA);
            }
            if ($scenario !== 'cache-id.latte') {
                return self::clones($engine, $resolver->resolve(self::NAME), $alternate, $scenario === 'clone-both.latte');
            }
            $partial = self::customId($engine, $resolver, 'page');
            $message = self::customId($engine, $alternate, 'email');
        }
        if (trim($message) !== 'Email Open today') {
            throw new LogicException('The alternate resolver rendered the wrong partial');
        }
        return $partial;
    }

    private static function cacheFile(Engine $engine): string
    {
        $directory = dirname(__DIR__, 3) . '/storage/custom';
        $disabled = isset($_GET['disabled']);
        $engine->setCacheDirectory($disabled ? null : $directory);
        $before = $engine->getCacheFile(self::NAME);
        if (!$disabled) {
            $engine->warmupCache(self::NAME);
            if (dirname($before) !== $directory || !is_file($before)) {
                throw new LogicException('Warmup wrote to a different cache file');
            }
        }
        $html = $engine->renderToString(self::NAME, self::DATA);
        if ($engine->getCacheFile(self::NAME) !== $before || ($disabled && is_file($before))) {
            throw new LogicException('Rendering changed the cache configuration');
        }
        return $html;
    }

    private static function customId(Engine $engine, TemplateResolverInterface $resolver, string $tenant): string
    {
        $loader = new class ($resolver, $tenant) extends ModuleLoader {
            public function __construct(TemplateResolverInterface $resolver, private string $tenant)
            {
                parent::__construct($resolver);
            }

            public function getUniqueId(string $name): string
            {
                return match ($_GET['id']) {
                    'prefix' => 'tenant-a:' . parent::getUniqueId($name),
                    'suffix' => parent::getUniqueId($name) . ':tenant-b',
                    'opaque' => hash('sha256', $this->tenant . ':' . $name),
                };
            }
        };
        $html = $engine->setLoader($loader)->renderToString(self::NAME, self::DATA);
        if ($engine->getLoader() !== $loader) {
            throw new LogicException('Rendering replaced the custom loader');
        }
        return $html;
    }

    private static function clones(Engine $engine, string $file, TemplateResolverInterface $alternate, bool $both): string
    {
        $original = $engine->getLoader();
        $loaders = [self::NAME => $original, $file => new FileLoader()];
        foreach (isset($_GET['files']) ? array_reverse($loaders) : $loaders as $name => $loader) {
            $templates[$name] = $engine->setLoader($loader)->createTemplate($name, self::DATA);
        }
        $email = $engine->setLoader(new FileLoader())->createTemplate($alternate->resolve(self::NAME), self::DATA);
        $engine->setLoader($original);
        if (trim(self::render(clone $email)) !== 'Email Open today') {
            throw new LogicException('Unexpected filesystem-only preview');
        }
        $preview = self::render(clone $templates[$file]);
        if (isset($_GET['alternate'])) {
            $engine->setLoader(new ModuleLoader($alternate));
        }
        $template = $templates[self::NAME];
        $copy = clone $template;
        if ($both && self::render($template) !== $preview) {
            throw new LogicException('Unexpected original partial');
        }
        $partial = self::render($copy);
        if ($partial !== $preview) {
            throw new LogicException('Unexpected cloned partial');
        }
        return $partial;
    }

    private static function render(Template $template): string
    {
        return $template->capture(fn () => $template->render());
    }
}
