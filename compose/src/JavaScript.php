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

    /** Merge cumulative counter snapshots once per document, then add independent documents. */
    public static function report(array $assets): array
    {
        $records = fopen(self::LOG, 'r');
        if (!flock($records, LOCK_SH)) throw new RuntimeException('Cannot lock JavaScript hits');
        try {
            $pages = self::snapshotOffsets($records, $assets);
            $files = [];
            foreach ($assets as $file => $asset) {
                $sums = array_fill(0, $asset['count'], 0);
                foreach ($pages[$file] ?? [] as $offsets) {
                    foreach (self::maxima($records, $offsets) as $i => $value) {
                        $sums[$i] += $value;
                        if ($sums[$i] > 9007199254740991) throw new RuntimeException('Invalid JavaScript count');
                    }
                }
                $files[$file] = ['sha256' => $asset['sha256'], 'counters' => $sums];
            }
            return $files;
        } finally {
            fclose($records);
        }
    }

    // Interleaved documents can have thousands of counters each. Retain only
    // byte offsets between passes, under the same shared lock.
    private static function snapshotOffsets($records, array $assets): array
    {
        $pages = [];
        $offset = 0;
        while (($record = fgets($records)) !== false) {
            [$file, $id, $values] = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            if (!isset($assets[$file]) || count($values) !== $assets[$file]['count']) {
                throw new RuntimeException('Unexpected JavaScript snapshot');
            }
            $pages[$file][$id][] = $offset;
            $offset += strlen($record);
        }
        return $pages;
    }

    private static function maxima($records, array $offsets): array
    {
        $maxima = [];
        foreach ($offsets as $offset) {
            if (fseek($records, $offset) !== 0 || ($record = fgets($records)) === false) {
                throw new RuntimeException('Cannot read JavaScript snapshot');
            }
            [, , $values] = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            if (!$maxima) {
                $maxima = $values;
                continue;
            }
            foreach ($values as $i => $value) {
                $maxima[$i] = max($maxima[$i], $value);
            }
        }
        return $maxima;
    }
}
