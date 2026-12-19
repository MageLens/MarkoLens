<?php

declare(strict_types=1);

use Latte\Engine;
use Marko\View\{TemplateResolverInterface, ViewConfig};
use MarkoLens\Coverage;
use Twig\Environment;

$app = require __DIR__ . '/bootstrap.php';
$resolver = $app->container->get(TemplateResolverInterface::class);
$twig = $app->container->get(ViewConfig::class)->extension() === '.twig';
$engine = $app->container->get($twig ? Environment::class : Engine::class);

$files = [];
foreach ($resolver->all() as $name) {
    $path = Coverage::path($resolver, $name);
    // Compile without rendering. The exact same probes run on subsequent requests.
    if ($twig) {
        $engine->compileSource($engine->getLoader()->getSourceContext($name));
    } else {
        $engine->compile($name);
    }
    $files[$path] = ['sha256' => hash_file('sha256', $path), 'lines' => Coverage::takeLines()];
}
if (!$files) {
    throw new RuntimeException('No Marko templates found');
}
ksort($files);
$dir = 'storage/markolens';
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$inventory = json_encode($files, JSON_THROW_ON_ERROR);
if (file_put_contents("$dir/inventory.json", $inventory) !== strlen($inventory)
    || file_put_contents("$dir/hits.jsonl", '') !== 0) {
    throw new RuntimeException('Cannot initialize template coverage');
}
$app->shutdown();
