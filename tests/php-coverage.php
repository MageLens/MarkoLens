<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MarkoLens\PhpCoverage;

require '/opt/markolens/Coverage.php';
require '/opt/markolens/PhpCoverage.php';

$file = 'storage/markup.php';
file_put_contents($file, <<<'SOURCE'
<?php
function renderMarkup(): void
{
    ?>
    <p>Static text</p>
    <?php
}
function unused(): int { return 12; }
renderMarkup();
SOURCE);
$inventory = [$file => hash_file('sha256', $file)];
ob_start();
pcov\start();
require $file;
$hits = PhpCoverage::collect($inventory);
ob_end_clean();

$report = PhpCoverage::report($inventory, $hits);
unlink($file);
$lines = (array) $report[$file]['lines'];
if ($lines !== [8 => 0, 9 => 1]) {
    throw new LogicException('Expected only the unused return and the call, got ' . json_encode($lines));
}
