<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MarkoLens\Coverage;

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
$requests = 0;
while (($record = fgets($records)) !== false) {
    ++$requests;
    foreach (json_decode($record, true, flags: JSON_THROW_ON_ERROR) as $path => $lines) {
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

$sources = [];
foreach ($files as $path => $file) {
    $source = Coverage::projectPath($path) === $path ? file_get_contents($path) : false;
    if ($source === false || hash('sha256', $source) !== $file['sha256']) {
        throw new RuntimeException("Template changed during coverage: $path. Recreate the container.");
    }
    $sources[$path] = $source;
}

// Give the offline renderer the exact sources we verified, without mounting the application there.
echo json_encode(compact('files', 'sources'), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
