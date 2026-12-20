<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace App\Catalog;

use LogicException;
use Marko\Routing\Http\Response;
use Twig\Environment;
use Twig\Error\{LoaderError, RuntimeError};
use Twig\Loader\{ArrayLoader, ChainLoader, FilesystemLoader, LoaderInterface};
use Twig\TemplateWrapper;
use Twig\TwigFunction;

final class TwigDispatch
{
    public static function page(Environment $twig, string $scenario): Response
    {
        $marko = $twig->getLoader();
        $path = $marko->getCacheKey('catalog::index');
        $distinct = isset($_GET['distinct']);
        $root = dirname(__DIR__, 3);
        $files = new FilesystemLoader(dirname($path), $distinct ? $root : $root . '/public');
        if (($files->getCacheKey('index.twig') === $path) === $distinct) {
            throw new LogicException('Unexpected filesystem cache key');
        }

        $reverse = str_ends_with($scenario, '-filesystem.twig');
        $outer = $reverse ? 'index.twig' : 'catalog::index';
        $inner = $reverse ? 'catalog::index' : 'index.twig';
        if (str_starts_with($scenario, 'block-')) {
            $twig->setLoader($reverse ? $files : $marko);
            $loader = $reverse ? $marko : $files;
            $preview = static function (array $context, string $block) use ($twig, $loader, $inner): string {
                $saved = $twig->getLoader();
                try {
                    $twig->setLoader($loader);
                    return $twig->load($inner)->renderBlock($block, ['shop' => $context['shop']]);
                } finally {
                    $twig->setLoader($saved);
                }
            };
            $twig->addFunction(new TwigFunction('preview_block', $preview, ['needs_context' => true, 'is_safe' => ['html']]));
        } else {
            $twig->setLoader(new ChainLoader([$files, $marko]));
        }

        $loader = $twig->getLoader();
        $inline = str_starts_with($scenario, 'macro-inline-');
        if (isset($_GET['warm'])) {
            $twig->load($outer);
        }
        $page = $inline ? $twig->createTemplate(
            '{% import outer as host %}{% from inner import card %}{{ card(shop) }} {{ host.heading(title) }}',
            isset($_GET['named']) ? 'preview' : null,
        ) : $twig->load($outer);
        $data = ['title' => 'Market', 'available' => true, 'shop' => 'Preview', 'outer' => $outer, 'inner' => $inner];
        $data['candidates'] = isset($_GET['string']) ? $inner : (isset($_GET['single']) ? [$inner] : ['missing.twig', $inner]);
        if (isset($_GET['missing'])) {
            try {
                $page->render(['candidates' => ['missing.twig', 'absent.twig']] + $data);
                throw new LogicException('Expected a failed fallback import');
            } catch (LoaderError $error) {
                if (!str_contains($error->getRawMessage(), 'absent.twig')) {
                    throw $error;
                }
            }
        }
        if (isset($_GET['error'])) {
            // Throw inside the nested print, then render the same object again.
            $broken = new class implements \Stringable {
                public function __toString(): string
                {
                    throw new RuntimeError('Preview failed');
                }
            };
            try {
                $page->render(['shop' => $broken] + $data);
                throw new LogicException('Expected a nested render failure');
            } catch (RuntimeError $error) {
                if ($error->getRawMessage() !== 'Preview failed' || $twig->getLoader() !== $loader) {
                    throw $error;
                }
            }
        }
        $html = $page->render($data);
        if ($page->hasBlock('repeat') && trim($page->renderBlock('repeat', $data)) !== '<small>Preview</small>') {
            throw new LogicException('A standalone block lost the page import');
        }
        if ($twig->getLoader() !== $loader || (!$inline && $page->getTemplateName() !== $outer)) {
            throw new LogicException('The outer loader or template identity changed');
        }
        $owner = $inline ? $twig->load($outer) : $page;
        try {
            $twig->setLoader($reverse ? $marko : $files);
            if (($twig->load($inner) === $owner) === $distinct) {
                throw new LogicException('Unexpected template reuse');
            }
        } finally {
            $twig->setLoader($loader);
        }
        return Response::html($html);
    }

    public static function restoreChain(Environment $twig, LoaderInterface $original, string $variant): void
    {
        if ($variant === 'plain') {
            $twig->setLoader($original);
            return;
        }
        $preview = $twig->getLoader();
        $ready = false;
        $lazy = (static function () use ($original, &$ready) {
            if (!$ready) {
                throw new LogicException('The chain was evaluated before its first use');
            }
            yield $original;
        })();
        $chain = match ($variant) {
            'chain-array.twig' => new ChainLoader([$original]),
            'chain-iterator.twig' => new ChainLoader(new \ArrayIterator([$original])),
            'nested' => new ChainLoader(new \ArrayIterator([new ChainLoader($lazy)])),
            default => new ChainLoader($lazy),
        };
        $twig->setLoader($chain);
        if ($variant === 'appended') {
            // Both children have selected this file. Marko must remain first.
            $chain->addLoader($preview);
        }
        $ready = true;
        if ($variant === 'explicit' || $variant === 'appended') {
            $expected = $variant === 'appended' ? [$original, $preview] : [$original];
            if ($chain->getLoaders() !== $expected || $chain->getLoaders() !== $expected) {
                throw new LogicException('Materializing the chain changed its children');
            }
        }
    }

    public static function footer(Environment $twig, LoaderInterface $original, array $data, string $preview): TemplateWrapper
    {
        $variant = $_GET['chain'] ?? 'single';
        $theme = new ArrayLoader(['catalog::footer' => 'Theme footer']);
        $chain = match ($variant) {
            'plain' => $original,
            'theme' => new ChainLoader([new FilesystemLoader(dirname(__DIR__, 3) . '/email'), $original]),
            'nested' => new ChainLoader([new ChainLoader([$original])]),
            'override' => new ChainLoader([$theme, $original]),
            'appended' => new ChainLoader(),
            default => new ChainLoader([$original]),
        };
        if ($variant === 'before') {
            $twig->setLoader($chain);
        }
        $saved = $twig->load('catalog::footer');
        $twig->setLoader($chain);
        if ($variant === 'appended') {
            $chain->addLoader($original);
        }
        if ($variant === 'override' && $twig->render('catalog::footer') !== 'Theme footer') {
            throw new LogicException('Expected the theme to win a new lookup');
        }
        if ($variant === 'temporary' || $variant === 'appended') {
            $file = $original->getCacheKey('catalog::footer');
            try {
                $twig->setLoader(new FilesystemLoader(dirname($file), dirname(__DIR__, 3) . '/public'));
                if ($twig->render(basename($file), $data) !== $preview) {
                    throw new LogicException('Temporary preview changed');
                }
                $twig->render(basename($file), ['days' => []]);
                throw new LogicException('Expected a missing shop in the preview');
            } catch (RuntimeError $error) {
                if (!str_contains($error->getRawMessage(), 'shop')) {
                    throw $error;
                }
            } finally {
                $twig->setLoader($chain);
            }
        }
        if ($twig->getLoader() !== $chain || (isset($_GET['direct']) && $saved->render($data) !== $preview)) {
            throw new LogicException('The saved wrapper or its loader changed');
        }
        return $saved;
    }
}
