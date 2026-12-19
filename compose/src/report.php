<?php

declare(strict_types=1);

set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'MarkoLens: ' . $error->getMessage() . PHP_EOL);
    exit(1);
});

$dir = 'storage/markolens';
$files = json_decode(file_get_contents("$dir/inventory.json"), true, flags: JSON_THROW_ON_ERROR);
$records = fopen("$dir/hits.jsonl", 'r');
if (!flock($records, LOCK_SH)) {
    throw new RuntimeException('Cannot lock template hits');
}
$requests = 0;
while (($record = fgets($records)) !== false) {
    ++$requests;
    foreach (json_decode($record, true, flags: JSON_THROW_ON_ERROR) as $path => $lines) {
        foreach ($lines as $line => $hits) {
            if (!isset($files[$path]['lines'][$line]) || !is_int($hits) || $hits < 1) {
                throw new RuntimeException("Unexpected template hit: $path:$line");
            }
            $files[$path]['lines'][$line] += $hits;
        }
    }
}
fclose($records);
if (!$requests) {
    throw new RuntimeException('No HTTP requests recorded. Visit the application first.');
}

$totals = ['covered' => 0, 'total' => 0];
$sources = [];
foreach ($files as $path => $file) {
    $source = file_get_contents($path);
    if ($source === false || hash('sha256', $source) !== $file['sha256']) {
        throw new RuntimeException("Template changed during coverage: $path. Recreate the container.");
    }
    $sources[$path] = preg_split('/\r\n|\r|\n/', $source);
    $totals['covered'] += count(array_filter($file['lines']));
    $totals['total'] += count($file['lines']);
}

$output = "$dir/report";
if (!is_dir($output)) {
    mkdir($output, 0700);
}
$summary = json_encode(compact('totals', 'files'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
ob_start();
require __DIR__ . '/html.php';
$html = ob_get_clean();
foreach (['coverage-summary.json' => $summary . "\n", 'index.html' => $html] as $name => $contents) {
    if (file_put_contents("$output/$name", $contents) !== strlen($contents)) {
        throw new RuntimeException("Cannot write $name");
    }
}
