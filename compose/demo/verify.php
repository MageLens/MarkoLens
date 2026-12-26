<?php
/*
 * Copyright (c)  MageLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

$expected = [
    'redirects a guest from the dashboard to sign-in',
    'shows only permitted navigation to an editor',
    'shows an escaped sign-in notice only once',
    'filters article drafts on the dashboard',
];
$report = simplexml_load_file('database/results.xml', options: LIBXML_NONET);
if (!$report || $report->xpath('//failure|//error|//skipped')) {
    throw new RuntimeException('Missing or unsuccessful native test results.');
}
$names = [];
foreach ($report->xpath('//testcase') as $case) {
    $names[] = preg_replace('/^Marko Admin Panel (?:› )?/', '', (string) $case['name']);
}
sort($names);
sort($expected);
if ($names !== $expected) {
    throw new RuntimeException('Unexpected admin journeys: ' . json_encode($names));
}
echo "All four Admin Panel journeys passed.\n";
