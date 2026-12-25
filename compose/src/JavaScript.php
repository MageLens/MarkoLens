<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use RuntimeException;

final class JavaScript
{
    private const string LOG = 'storage/markolens/snapshots.jsonl';

    public static function receive(array $inventory): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST'
            || !hash_equals($inventory['token'], $_SERVER['HTTP_X_MARKOLENS'] ?? '')) {
            http_response_code(403);
            return;
        }
        $input = file_get_contents('php://input', length: 4_194_305);
        $data = json_decode($input, true, depth: 4);
        $file = $data['file'] ?? null;
        $id = $data['id'] ?? null;
        $values = $data['counters'] ?? null;
        if (strlen($input) > 4_194_304 || !is_string($file) || !isset($inventory['assets'][$file])
            || !is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id)
            || !is_array($values) || !array_is_list($values) || count($values) !== $inventory['assets'][$file]['count']
            || array_any($values, static fn($n) => !is_int($n) || $n < 0 || $n > 9007199254740991)) {
            http_response_code(400);
            return;
        }
        $record = json_encode([$file, $id, $values], JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents(self::LOG, $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Cannot write JavaScript coverage');
        }
        http_response_code(204);
    }

    /** Only the highest value per document and counter contributes to the offline merge. */
    public static function report(array $inventory): array
    {
        $assets = $inventory['assets'];
        $pages = [];
        $records = fopen(self::LOG, 'r');
        if (!flock($records, LOCK_SH)) throw new RuntimeException('Cannot lock JavaScript hits');
        while (($record = fgets($records)) !== false) {
            [$file, $id, $values] = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            if (!isset($assets[$file]) || count($values) !== $assets[$file]['count']) {
                throw new RuntimeException('Unexpected JavaScript snapshot');
            }
            foreach ($values as $i => $value) {
                $pages[$file][$id][$i] = max($pages[$file][$id][$i] ?? 0, $value);
            }
        }
        fclose($records);

        $baseline = file_get_contents('storage/markolens/istanbul.json');
        if (hash('sha256', $baseline) !== $inventory['baselineHash']) {
            throw new RuntimeException('JavaScript baseline changed during coverage. Recreate the container.');
        }
        // Keep numeric-key objects intact, including empty function and branch maps.
        $scripts = json_decode($baseline, flags: JSON_THROW_ON_ERROR);
        $files = [];
        foreach ($assets as $file => $asset) {
            $files[$file] = [
                'sha256' => $asset['sha256'],
                'baseline' => $scripts->{$file},
                'pages' => array_values($pages[$file] ?? []),
            ];
        }
        return $files;
    }
}
