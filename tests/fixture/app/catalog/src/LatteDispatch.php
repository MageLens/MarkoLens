<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace App\Catalog;

use Latte\Engine;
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
