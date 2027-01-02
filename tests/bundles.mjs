// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readJson } from '@magelens/core/shared-coverage/v1/data';
import { chromium } from '@playwright/test';

const [url, report, output] = process.argv.slice(2);
const endpoint = url + '/__markolens/javascript';
const documents = 260;
const browser = await chromium.launch({ executablePath: process.env.CHROME_FOR_TESTING });
try {
    const page = await browser.newPage();
    await page.goto(url);
    const snapshots = [];
    const uploaded = page.waitForResponse(response => {
        if (response.url() !== endpoint || response.status() !== 204) return false;
        snapshots.push(response.request());
        return snapshots.length === 2;
    });
    await Promise.all([uploaded, page.addScriptTag({ url: url + '/burst.js' })]);
    const bodies = snapshots.map(request => request.postDataBuffer());
    assert.ok(bodies.every(body => body.length > 32768 && body.length < 60000));
    const [first, second] = bodies.map(body => JSON.parse(body));
    assert.equal(first.id, second.id);
    assert.notDeepEqual(first.counters, second.counters);

    // Holding all these documents' decoded counters would exceed PHP's 128 MB limit.
    const headers = { 'X-MarkoLens': snapshots[0].headers()['x-markolens'] };
    for (const id of [null, 1, first.id + '\n', 'A'.repeat(32)]) {
        const response = await page.request.post(endpoint, { headers, data: { ...first, id } });
        assert.equal(response.status(), 400);
    }
    const post = async data => {
        const response = await page.request.post(endpoint, { headers, data });
        assert.equal(response.status(), 204);
    };
    const counters = first.counters.map((n, i) => Math.max(n, second.counters[i]));
    for (let i = 1; i < documents; i++) {
        await post({ file: first.file, id: i.toString(16).padStart(32, '0'), counters });
    }
    // Late snapshots from the original document must still merge with it.
    await post(first);
    await post(second);
} finally {
    await browser.close();
}

execFileSync(report, [output], { stdio: 'inherit' });
const { javascript } = readJson(output + '/coverage-summary.json');
const burst = javascript.files['public/burst.js'];
assert.deepEqual(burst.lines, { 1: documents, 2: documents, 4: 0 });
assert.equal(javascript.totals.covered, 2);
assert.ok(javascript.totals.total - burst.metrics.Statements.total > 20000, 'Missing unused bundles');
