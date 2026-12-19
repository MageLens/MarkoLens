<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use Latte\Engine;
use Marko\View\TemplateResolverInterface;
use MarkoLens\Coverage;

// Let the built-in server serve public assets without booting or measuring Marko.
$path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
if (preg_match('~^/[\w./-]+\.(?:css|m?js|png|jpe?g|gif|webp|svg|ico|woff2?)$~iD', $path)) {
    $asset = $_SERVER['DOCUMENT_ROOT'] . $path;
    if (realpath($asset) === $asset && is_file($asset)) {
        return false;
    }
}

[$app, $coverage] = require __DIR__ . '/bootstrap.php';
Coverage::beginRequest();
try {
    $app->handleRequest();
} finally {
    Coverage::record($coverage->engineClass === Engine::class ? $app->container->get(TemplateResolverInterface::class) : null);
    $app->shutdown();
}
