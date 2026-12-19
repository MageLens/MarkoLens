<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

Marko\Core\Application::boot(dirname(__DIR__))->handleRequest();
