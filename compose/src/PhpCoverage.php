<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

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
            if (isset($inventory[$file])) $files[$file] = $lines;
        }
        return $files;
    }

    public static function report(array $inventory, array $hits): array
    {
        if (!$inventory) return [];
        require __DIR__ . '/vendor/autoload.php';
        require __DIR__ . '/report-data.php';
        $root = getcwd();
        $scope = $hashes = $merged = $files = [];
        foreach ($inventory as $file => $digest) {
            $path = "$root/$file";
            $scope[$path] = $hashes["src/$file"] = $digest;
            if (isset($hits[$file])) $merged[$path] = $hits[$file];
            $files[$file] = ['sha256' => $digest, 'lines' => (object) []];
        }
        // Use the same executable ranges, token filtering and uncovered-file discovery as MageLens.
        $report = \applicationPhpReportData($scope, $merged, $hashes, 'HTTP', $root, $root);
        foreach ($report->getData()->lineCoverage() as $path => $lines) {
            $file = substr($path, strlen($root) + 1);
            ksort($lines);
            $files[$file]['lines'] = (object) array_map(static fn(?array $tests) => (int) (bool) $tests, $lines);
        }
        return $files;
    }
}
