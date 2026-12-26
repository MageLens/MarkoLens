<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MarkoLens\{Coverage, JavaScript, PhpCoverage};

$inventory = json_decode(file_get_contents('storage/markolens/application.json'), true, flags: JSON_THROW_ON_ERROR);
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
if ($path === '/__markolens/javascript') {
    require __DIR__ . '/JavaScript.php';
    JavaScript::receive($inventory);
    return;
}

// Serve the instrumented copy of in-scope scripts. No asset request contributes PHP hits.
if (preg_match('~^/[^\x00]+\.(?:css|m?js|png|jpe?g|gif|webp|svg|ico|woff2?)$~iD', $path)) {
    $asset = $_SERVER['DOCUMENT_ROOT'] . $path;
    if (realpath($asset) === $asset && is_file($asset)) {
        $script = $inventory['assets']['public' . $path] ?? null;
        if (!$script) return false;
        header('Content-Type: text/javascript; charset=utf-8');
        header('Cache-Control: no-store');
        readfile('storage/markolens/' . $script['id'] . '.js');
        return;
    }
}

require __DIR__ . '/PhpCoverage.php';
pcov\start();
[$app] = require __DIR__ . '/bootstrap.php';
Coverage::beginRequest();
try {
    $app->handleRequest();
} finally {
    try {
        Coverage::record(PhpCoverage::collect($inventory['php']));
    } finally {
        $app->shutdown();
    }
}
