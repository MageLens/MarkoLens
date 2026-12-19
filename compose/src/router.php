<?php

declare(strict_types=1);

use Marko\View\TemplateResolverInterface;
use MarkoLens\Coverage;

$app = require __DIR__ . '/bootstrap.php';
try {
    $app->handleRequest();
} finally {
    Coverage::record($app->container->get(TemplateResolverInterface::class));
    $app->shutdown();
}
