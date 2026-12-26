<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use RuntimeException;

final class Coverage
{
    /** @var array<string, array<int, int>>|null Counters are inactive during boot. */
    private static ?array $hits = null;

    public static function beginRequest(): void
    {
        self::$hits = [];
    }

    /** Always true so an inline condition probe preserves short-circuit evaluation. */
    public static function hit(string $path, int $line): true
    {
        if (self::$hits !== null) {
            self::$hits[$path][$line] = (self::$hits[$path][$line] ?? 0) + 1;
        }
        return true;
    }

    // Both drivers and inventory use canonical project-relative paths.
    public static function projectPath(string $file): ?string
    {
        if ($file === '') {
            return null;
        }
        $path = realpath($file);
        $root = getcwd() . '/';
        return $path && str_starts_with($path, $root) && is_file($path) ? substr($path, strlen($root)) : null;
    }

    public static function record(array $php): void
    {
        $record = json_encode(['templates' => self::$hits, 'php' => $php], JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents('storage/markolens/hits.jsonl', $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Cannot write template hits');
        }
    }
}
