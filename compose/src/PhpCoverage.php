<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use PhpToken;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;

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

    public static function report(array $inventory, array $hits, array $sources): array
    {
        if (!$inventory) return [];
        require __DIR__ . '/vendor/autoload.php';
        $filter = new Filter();
        $raw = [];
        foreach ($inventory as $file => $_) {
            $path = getcwd() . '/' . $file;
            $filter->includeFile($path);
            if (isset($hits[$file])) $raw[$path] = $hits[$file];
        }
        $coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
        $coverage->includeUncoveredFiles();
        $coverage->append(RawCodeCoverageData::fromLineCoverage($raw), 'HTTP');

        $measured = $coverage->getData()->lineCoverage();
        $files = [];
        foreach ($inventory as $file => $digest) {
            $lines = [];
            $code = self::phpLines($sources[$file]);
            foreach ($measured[getcwd() . '/' . $file] ?? [] as $line => $tests) {
                if ($tests !== null && isset($code[$line])) $lines[$line] = (int) (bool) $tests;
            }
            ksort($lines);
            $files[$file] = ['sha256' => $digest, 'lines' => (object) $lines];
        }
        return $files;
    }

    // Expanded executable ranges can span comments and literal HTML in mixed PHP files.
    private static function phpLines(string $source): array
    {
        $lines = [];
        foreach (PhpToken::tokenize(str_replace(["\r\n", "\r"], "\n", $source)) as $token) {
            if ($token->is([T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])) {
                continue;
            }
            foreach (explode("\n", $token->text) as $offset => $text) {
                if (trim($text) !== '') $lines[$token->line + $offset] = true;
            }
        }
        return $lines;
    }
}
