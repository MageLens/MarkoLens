<?php

declare(strict_types=1);

use Marko\View\ViewInterface;

return [
    'boot' => static function (ViewInterface $view): void {
        // Simulate an application warming a view during the inventory process.
        if (PHP_SAPI === 'cli') {
            $view->renderToString('catalog::unused', ['notice' => 'Preview']);
        }
    },
];
