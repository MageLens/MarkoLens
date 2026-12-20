<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MageLens\TwigCodeCoverage\TemplateParser;
use Marko\View\Latte\ModuleLoader as LatteModuleLoader;
use Marko\View\TemplateResolverInterface;
use Marko\View\Twig\ModuleLoader;
use Marko\View\ViewInterface;
use MarkoLens\Coverage;
use MarkoLens\LatteCoverage;
use MarkoLens\TwigIncludeCalls;
use Twig\{Environment, TwigFilter, TwigFunction, TwigTest};

// A module can render a view in its boot callback, before the first inventory compile.
$dir = 'storage/markolens';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
[$app, $coverage] = require __DIR__ . '/bootstrap.php';
// Resolve the application's view even when transient. Its factory may supply custom filters.
$view = $app->container->get(ViewInterface::class);
$engine = $coverage->engineFor($view) ?? $app->container->get($coverage->engineClass);
$resolver = $app->container->get(TemplateResolverInterface::class);

$twig = null;
if ($engine instanceof Environment) {
    // Named renderers can register callables that the default view doesn't know.
    // Inventory only parses source. The HTTP renderer must supply the implementations.
    $engine->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name));
    $engine->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name));
    $engine->registerUndefinedTestCallback(static fn (string $name): TwigTest => new TwigTest($name));
    // A loader earlier in a Twig chain can serve a different file for the same
    // name. Fingerprint the Marko file whose path is stored in this inventory.
    $moduleLoader = new ModuleLoader($resolver);
    $twig = new TemplateParser($engine);
    $includes = TwigIncludeCalls::register($engine);
} else {
    // Keep the view's compiler settings and extensions. Changing the loader
    // on a copy leaves the shared engine intact even if compilation throws.
    $engine = clone $engine;
    $engine->setLoader(new LatteModuleLoader($resolver));
}
$files = [];
foreach (templateNames($resolver, $app->modules) as $name) {
    $source = $twig !== null ? $moduleLoader->getSourceContext($name) : null;
    $path = Coverage::projectPath($source?->getPath() ?? $resolver->resolve($name))
        ?? throw new RuntimeException("Template outside the project: $name");
    if (isset($files[$path])) {
        continue;
    }

    if ($twig !== null) {
        $map = $twig->parse($source);
        $lines = $includes->linesFor($source);
        foreach ($map['units'] as $unit) {
            if (in_array($unit['kind'], ['expression', 'if', 'elseif', 'for'], true)) {
                $lines[$unit['line']] = 0;
            }
        }
        // TwigIncludeCalls already records resolved function calls, excluding macro declarations.
        foreach ($map['references'] as $reference) {
            if ($reference['form'] === 'tag' && in_array($reference['kind'], ['include', 'embed'], true)) {
                $lines[$reference['line']] = 0;
            }
        }
        ksort($lines);
        $files[$path] = ['sha256' => $map['fingerprint'], 'lines' => $lines];
    } else {
        $lines = LatteCoverage::linesFor($engine, $name, $path);
        $files[$path] = ['sha256' => hash_file('sha256', $path), 'lines' => $lines];
    }
}
if (!$files) {
    throw new RuntimeException('No Marko templates found');
}
ksort($files);
$inventory = json_encode($files, JSON_THROW_ON_ERROR);
if (file_put_contents("$dir/inventory.json", $inventory) !== strlen($inventory)
    || file_put_contents("$dir/hits.jsonl", '') !== 0) {
    throw new RuntimeException('Cannot initialize template coverage');
}
$app->shutdown();

// all() lists short names once. Each provider can also be selected by its full name.
function templateNames(TemplateResolverInterface $resolver, array $modules): Generator
{
    $providers = [];
    foreach ($modules as $module) {
        $target = $module->extra['marko']['templates_for'] ?? null;
        $providers[basename(is_string($target) ? $target : $module->name)][] = $module->name;
    }

    foreach ($resolver->all() as $name) {
        yield $name;
        [$short, $template] = explode('::', $name, 2);
        $group = $providers[$short] ?? [];
        if (count($group) < 2) {
            continue;
        }
        foreach ($group as $provider) {
            $qualified = "{$provider}::$template";
            if (array_any($resolver->getSearchedPaths($qualified), static fn (string $file) => is_file($file))) {
                yield $qualified;
            }
        }
    }
}
