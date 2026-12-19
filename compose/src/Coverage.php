<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MarkoLens;

use Marko\View\TemplateResolverInterface;
use RuntimeException;

final class Coverage
{
    /** @var array<int, int> Lines discovered by the compiler, including unexecuted branches. */
    private static array $lines = [];

    /** @var array<string, array<int, int>>|null Counters are inactive during boot. */
    private static ?array $hits = null;

    public static function beginRequest(): void
    {
        self::$hits = [];
    }

    public static function addLine(int $line): void
    {
        self::$lines[$line] = 0;
    }

    public static function takeLines(): array
    {
        $lines = self::$lines;
        self::$lines = [];
        ksort($lines);
        return $lines;
    }

    /** Always true so an inline condition probe preserves short-circuit evaluation. */
    public static function hit(string $name, int $line): true
    {
        if (self::$hits !== null) {
            self::$hits[$name][$line] = (self::$hits[$name][$line] ?? 0) + 1;
        }
        return true;
    }

    public static function path(TemplateResolverInterface $resolver, string $name): string
    {
        $path = realpath($resolver->resolve($name));
        $root = getcwd() . '/';
        if (!$path || !str_starts_with($path, $root)) {
            throw new RuntimeException("Template outside the project: $name");
        }

        return substr($path, strlen($root));
    }

    public static function record(TemplateResolverInterface $resolver): void
    {
        // Short and vendor-qualified names can resolve to the same template.
        $files = [];
        foreach (self::$hits as $name => $lines) {
            $path = self::path($resolver, $name);
            foreach ($lines as $line => $hits) {
                $files[$path][$line] = ($files[$path][$line] ?? 0) + $hits;
            }
        }

        $record = json_encode($files, JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents('storage/markolens/hits.jsonl', $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Cannot write template hits');
        }
    }
}
