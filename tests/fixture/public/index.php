<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

Marko\Core\Application::boot(dirname(__DIR__))->handleRequest();
