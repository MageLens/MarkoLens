<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace App\Catalog\Controller;

use App\Catalog\LatteDispatch;
use App\Catalog\TwigDispatch;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\View\TemplateResolverInterface;
use Marko\View\ViewInterface;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

final class CatalogController
{
    public function __construct(private ViewInterface $view, private ContainerInterface $container) {}

    #[Get('/')]
    public function index(): Response
    {
        $config = $this->container->get(ConfigRepositoryInterface::class);
        if ($config->has('catalog.macros')) {
            $twig = $this->container->get(Environment::class);
            if (isset($_GET['invalidate'])) {
                $twig->removeCache('catalog::details');
            }
            return Response::html($twig->render('catalog::index', ['shop' => 'Market']));
        }
        if ($config->has('catalog.dispatch')) {
            return TwigDispatch::page($this->container->get(Environment::class), $config->getString('catalog.dispatch'));
        }
        if ($config->has('catalog.embeds')) {
            $data = ['available' => !isset($_GET['sold']), 'title' => 'Market', 'notice' => 'Sold out'];
            $response = $this->view->render('catalog::index', $data);
            $engine = $this->container->get(Environment::class);
            $index = $engine->load('catalog::index');
            if ($index->hasBlock('panel') && trim($index->renderBlock('panel', $data)) !== "Market\nSold out") {
                throw new \LogicException('The standalone panel rendered unexpected content');
            }
            // Repeat the same embeds through filesystem and inline previews.
            // Only the Marko renders above may add hits to the enclosing source.
            $file = $this->container->get(TemplateResolverInterface::class)->resolve('catalog::index');
            $engine->setLoader(new ChainLoader([new FilesystemLoader(dirname($file)), $engine->getLoader()]));
            if ($engine->render(basename($file), $data) !== $response->body()
                || $engine->createTemplate(file_get_contents($file))->render($data) !== $response->body()) {
                throw new \LogicException('The embedded previews differ from the page');
            }
            return $response;
        }
        if ($this->container->has('catalog.alternate') && !isset($_GET['ordinary'])) {
            $alternate = $this->container->get('catalog.alternate');
            $repository = str_starts_with($config->getString('catalog.alternate'), 'repository.');
            $template = $this->container->has('catalog.message')
                ? $this->container->get('catalog.message')
                : ($repository ? 'catalog::footer' : 'catalog::unused');
            $params = ['available' => false, 'notice' => 'Today'];
            if ($alternate instanceof Environment) {
                $message = $alternate->render($template, $params);
            } elseif (isset($_GET['retained'])) {
                $saved = $alternate->createTemplate($template, $params);
                $alternate->setLoader($this->container->get(Engine::class)->getLoader());
                $message = $saved->capture(fn () => $saved->render());
            } else {
                $message = $alternate->renderToString($template, $params);
            }
            if (trim($message) !== ($repository ? '<input value="Today">' : 'Email Today')) {
                throw new \LogicException('The alternate resolver rendered the wrong file');
            }
        }
        $preview = $this->container->has('catalog.preview') ? 'catalog.preview' : null;
        // Only a shared environment should expose the controller's global to the main view.
        if ($this->container->has(Environment::class)) {
            $twig = $this->container->get($preview ?? Environment::class);
            $twig->addGlobal('catalogMessage', $preview ? ' open today ' : 'Open today');
            // Both named and anonymous inline templates include a real file.
            $inline = "{% if catalogMessage %}{{ include('catalog::partial') }}{% endif %}";
            if ($this->container->has('catalog.loaders')) {
                $chain = $twig->getLoader();
                if (!$chain instanceof ChainLoader || $chain !== $this->container->get('catalog.loaders')
                    || !$chain->getLoaders()[1] instanceof ChainLoader) {
                    throw new \LogicException('Expected the original Twig chain');
                }
                $chain->addLoader(new ArrayLoader(['preview.twig' => $inline]));
                $inline = "{{ include('preview.twig') }}";
            }
            $partial = $twig->createTemplate($inline, $preview)->render();
        } elseif ($config->has('catalog.latte_case')) {
            $partial = LatteDispatch::partial($this->container, $config->getString('catalog.latte_case'));
        } else {
            $latte = $this->container->get($preview ?? Engine::class);
            if ($latte === $this->container->get($preview ?? Engine::class)) {
                throw new \LogicException('Expected separate Latte engines');
            }
            // The same engine renders the same file twice. Only the module render counts.
            $file = $this->container->get(TemplateResolverInterface::class)->resolve('catalog::partial');
            $loaders = [$file => new FileLoader(), 'catalog::partial' => $latte->getLoader()];
            foreach ($preview ? array_reverse($loaders) : $loaders as $name => $loader) {
                $latte->setLoader($loader);
                $rendered[$name] = $latte->renderToString($name, ['label' => 'Open today']);
            }
            $latte->setLoader($loaders['catalog::partial']);
            $partial = $rendered['catalog::partial'];
            if ($partial !== $rendered[$file]) {
                throw new \LogicException('Unexpected filesystem render');
            }
        }

        $shop = 'Market';
        $identity = null;
        $saved = null;
        if ($this->container->has('catalog.original')) {
            // Preview the warmed footer through the filesystem, then restore
            // the loader captured at boot before rendering the whole page.
            $page = $this->container->get('catalog.page');
            $original = $this->container->get('catalog.original');
            $footer = $this->container->get(TemplateResolverInterface::class)->resolve('catalog::footer');
            $data = ['shop' => 'Preview', 'days' => []];
            if ($page instanceof Environment) {
                if ($original->getCacheKey('catalog::footer') !== $footer) {
                    throw new \LogicException('The saved loader must return the original file path');
                }
                if (isset($_GET['debug'])) {
                    $page->enableDebug();
                }
                if (isset($_GET['loose'])) {
                    $page->disableStrictVariables();
                }
                // With a separate root Twig uses the same absolute key as Marko.
                $page->setLoader(new FilesystemLoader(dirname($footer), dirname(__DIR__, 4) . '/public'));
                if ($config->has('catalog.chain')) {
                    $wrapper = $page->load(basename($footer));
                    if ($wrapper !== $this->container->get('catalog.footer')) {
                        throw new \LogicException('The preview did not reuse the saved wrapper');
                    }
                    $html = $wrapper->render($data);
                } elseif ($config->has('catalog.identity')) {
                    $wrapper = $page->load(basename($footer));
                    $html = $wrapper->render($data);
                    $identity = $wrapper->getTemplateName() . '|' . trim($html);
                } else {
                    $html = $page->render(basename($footer), $data);
                }
            } else {
                $page->setLoader(new FileLoader());
                $html = $page->renderToString($footer, $data);
            }
            if ($config->has('catalog.chain')) {
                TwigDispatch::restoreChain($page, $original, $_GET['chain'] ?? $config->getString('catalog.chain'));
            } elseif ($page instanceof Environment && isset($_GET['theme'])) {
                $theme = new FilesystemLoader(dirname(__DIR__, 4) . '/theme');
                $page->setLoader(new ChainLoader([$theme, $original]));
                if (trim($page->render('catalog::unused', ['notice' => 'preview'])) !== 'Theme preview') {
                    throw new \LogicException('Expected the theme to take precedence');
                }
            } else {
                $page->setLoader($original);
            }
            if ($identity !== null) {
                $identity .= '|' . $page->load('catalog::footer')->getTemplateName();
            } elseif (trim($html) !== '<footer>Preview</footer>') {
                throw new \LogicException('Unexpected footer preview');
            }
            if ($config->has('catalog.wrapper')) {
                $saved = TwigDispatch::footer($page, $original, $data, $html);
            }
            if ($config->has('catalog.inline_order')) {
                $after = $config->getString('catalog.inline_order') === 'inline-after.twig';
                if ($after) {
                    $saved = $page->load('catalog::footer');
                }
                try {
                    $page->createTemplate(isset($_GET['error']) ? '{{' : '{{ message }}');
                    if (isset($_GET['error'])) {
                        throw new \LogicException('Expected an inline syntax error');
                    }
                } catch (SyntaxError $error) {
                    if (!isset($_GET['error'])) {
                        throw $error;
                    }
                }
                if ($page->getLoader() !== $original) {
                    throw new \LogicException('Inline compilation did not restore the loader');
                }
                $saved ??= $page->load('catalog::footer');
            }
            if (isset($_GET['direct']) && $this->container->has('catalog.footer')) {
                if ($this->container->get('catalog.footer')->render($data) !== $html) {
                    throw new \LogicException('The retained footer changed after the preview');
                }
            }
            if ($page instanceof Environment && isset($_GET['switch'])) {
                $page->removeCache('catalog::footer');
                $page->render('catalog::footer', $data);
                $page->setLoader($_GET['switch'] === 'theme'
                    ? new ChainLoader([new ArrayLoader(['catalog::footer' => 'Theme footer']), $original])
                    : new FilesystemLoader(dirname(__DIR__, 4) . '/email'));
                // Surface the selected template in the page for the plain Marko comparison.
                $shop = trim(strip_tags($page->render('catalog::footer', ['shop' => $shop, 'days' => []])));
                $page->setLoader($original);
            }
        }

        if (isset($_GET['email'])) {
            $mail = $this->container->get('catalog.email');
            $subject = $mail instanceof Environment
                ? $mail->resolveTemplate(['catalog::unused', 'subject.twig'])->render(['notice' => 'Market', 'shop' => 'Market'])
                : $mail->renderToString('subject.latte', ['shop' => 'Market']);
            if (trim($subject) !== 'News from Market') {
                throw new \LogicException('Unexpected email subject');
            }
        }

        return $this->view->render('catalog::index', [
            'title' => 'Tea & <Coffee>',
            'available' => true,
            'price' => '€5',
            'notice' => 'Sold out',
            'shop' => $shop,
            'days' => ['Saturday', 'Sunday'],
            'partial' => trim($partial),
            'identity' => $identity,
            'use_from' => isset($_GET['from']),
            'footer' => $this->container->has('catalog.footer') ? $this->container->get('catalog.footer') : $saved,
        ]);
    }
}
