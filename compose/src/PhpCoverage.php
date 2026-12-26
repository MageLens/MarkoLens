<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use MageLens\Core\PhpCoverage\V1 as Php;

final class PhpCoverage
{
    public static function collect(array $inventory): array
    {
        \pcov\stop();
        $root = getcwd() . '/';
        $scope = array_map(static fn(string $file) => $root . $file, array_keys($inventory));
        $files = [];
        foreach (\pcov\collect(\pcov\inclusive, $scope) as $path => $lines) {
            $file = substr($path, strlen($root));
            if (!isset($inventory[$file])) continue;
            // Persist a mismatch in this request's log even if the source is restored before export.
            $files[$file] = Coverage::projectPath($path) === $file && hash_file('sha256', $path) === $inventory[$file]
                ? $lines
                : null;
        }
        return $files;
    }

    public static function report(array $inventory, array $hits): array
    {
        if (!$inventory) return [];
        require_once '/opt/report/vendor/autoload.php';
        require_once '/opt/php-coverage/index.php';
        $root = getcwd();
        $scope = $raw = $hashes = [];
        foreach ($inventory as $file => $digest) {
            $path = "$root/$file";
            $scope[$path] = $hashes["src/$file"] = $digest;
            if (isset($hits[$file])) $raw[$path] = $hits[$file];
        }
        $report = Php\reportData($scope, $raw, $hashes, 'HTTP', $root, $root);
        // Core already filtered executable lines. Another analysis can restore literal HTML and PHP tags.
        $measured = $report->getData(raw: true)->lineCoverage();
        $files = [];
        foreach ($inventory as $file => $digest) {
            $lines = array_map(static fn(array $tests): int => (int) (bool) $tests, $measured["$root/$file"] ?? []);
            ksort($lines);
            $files[$file] = ['sha256' => $digest, 'lines' => (object) $lines];
        }
        return $files;
    }
}
