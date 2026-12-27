<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MarkoLens\{Coverage, JavaScript, PhpCoverage};

require __DIR__ . '/PhpCoverage.php';
require __DIR__ . '/JavaScript.php';
require __DIR__ . '/Coverage.php';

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
$inventory = json_decode(file_get_contents("$dir/application.json"), true, flags: JSON_THROW_ON_ERROR);
$merged = [];
$requests = 0;
while (($record = fgets($records)) !== false) {
    ++$requests;
    $request = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
    foreach ($request['php'] as $path => $lines) {
        if (!isset($inventory['php'][$path])) throw new RuntimeException("Unexpected PHP hit: $path");
        if ($lines === null) throw new RuntimeException("PHP changed during coverage: $path. Recreate the container.");
        foreach ($lines as $line => $hit) {
            if (!in_array($hit, [-1, 1], true)) throw new RuntimeException("Invalid PHP hit: $path:$line");
            $merged[$path][$line] = max($merged[$path][$line] ?? -1, $hit);
        }
    }
    foreach ($request['templates'] as $path => $lines) {
        if (!isset($files[$path])) {
            throw new RuntimeException("Unexpected template hit: $path is outside the startup inventory.");
        }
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

$javascript = $inventory['assets'];
$scope = $inventory['scope'];
$scope['run'] = $inventory['baselineHash'];
$sources = [];
$digests = array_map(static fn(array $file) => $file['sha256'], $files + $javascript);
foreach ($digests + $inventory['php'] as $path => $digest) {
    $source = Coverage::projectPath($path) === $path ? file_get_contents($path) : false;
    if ($source === false || hash('sha256', $source) !== $digest) {
        $type = isset($files[$path]) ? 'Template' : (isset($inventory['php'][$path]) ? 'PHP' : 'JavaScript');
        throw new RuntimeException("$type changed during coverage: $path. Recreate the container.");
    }
    $sources[$path] = $source;
}

$php = PhpCoverage::report($inventory['php'], $merged);

// One JSON value per line. Keep the nested Istanbul maps out of PHP memory.
echo json_encode(compact('files', 'php', 'javascript', 'sources', 'scope'), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
$baseline = fopen("$dir/istanbul.json", 'r');
$hash = hash_init('sha256');
while (!feof($baseline)) {
    $chunk = fread($baseline, 65536);
    if ($chunk === false) throw new RuntimeException('Cannot read Istanbul inventory');
    hash_update($hash, $chunk);
    echo $chunk;
}
fclose($baseline);
if (hash_final($hash) !== $inventory['baselineHash']) {
    throw new RuntimeException('JavaScript baseline changed during coverage. Recreate the container.');
}
echo "\n";
foreach (JavaScript::snapshots($javascript) as $snapshot) {
    echo json_encode($snapshot, JSON_THROW_ON_ERROR), "\n";
}
