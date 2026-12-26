// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const [url, report, output] = process.argv.slice(2);
const browser = await chromium.launch();
try {
    const page = await browser.newPage();
    await page.goto(url);
    const snapshots = [];
    const uploaded = page.waitForResponse(response => {
        if (response.url() !== url + '/__markolens/javascript' || response.status() !== 204) return false;
        snapshots.push(response.request().postDataBuffer());
        return snapshots.length === 2;
    });
    await Promise.all([uploaded, page.addScriptTag({ url: url + '/burst.js' })]);
    assert.ok(snapshots.every(body => body.length > 32768 && body.length < 60000));
    const [first, second] = snapshots.map(body => JSON.parse(body));
    assert.equal(first.id, second.id);
    assert.notDeepEqual(first.counters, second.counters);
} finally {
    await browser.close();
}

execFileSync(report, [output], { stdio: 'inherit' });
const { javascript } = JSON.parse(readFileSync(output + '/coverage-summary.json'));
const burst = javascript.files['public/burst.js'];
assert.deepEqual(burst.lines, { 1: 1, 2: 1, 4: 0 });
assert.equal(javascript.totals.covered, 2);
assert.ok(javascript.totals.total - burst.metrics.Statements.total > 20000, 'Missing unused bundles');
