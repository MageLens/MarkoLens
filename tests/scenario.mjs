import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';

const [engine, url, output, report] = process.argv.slice(2);
const view = name => `app/catalog/resources/views/${name}.${engine}`;
const browser = await chromium.launch();

try {
    const page = await browser.newPage();
    for (const hits of [1, 2]) {
        const response = await page.goto(url);
        assert.equal(response.status(), 200);
        assert.equal(await page.locator('h1').textContent(), 'Tea & <Coffee>');
        const color = await page.locator('h1').evaluate(title => getComputedStyle(title).color);
        assert.equal(color, 'rgb(20, 70, 95)');
        assert.deepEqual(await page.locator('span').allTextContents(), ['Saturday', 'Sunday']);
        assert.equal(await page.locator('p').textContent(), '€5');
        assert.equal(await page.locator('footer').textContent(), 'Market');

        execFileSync(report, [output], { stdio: 'inherit' });
        const { files, totals } = JSON.parse(readFileSync(resolve(output, 'coverage-summary.json')));
        assert.deepEqual(Object.keys(files).sort(), ['footer', 'index', 'unused'].map(view));
        assert.deepEqual(files[view('index')].lines, { 2: hits, 3: hits, 4: hits, 6: 0, 8: hits });
        assert.deepEqual(files[view('footer')].lines, { 1: hits, 2: hits, 3: 2 * hits });
        assert.deepEqual(files[view('unused')].lines, { 1: 0 });
        assert.deepEqual(totals, { covered: 7, total: 9 });
    }

    await page.goto(pathToFileURL(resolve(output, 'index.html')).href);
    assert.match(await page.locator('body').textContent(), /7 \/ 9/);
    assert.equal(await page.locator('.covered').count(), 7);
    assert.equal(await page.locator('.missed').count(), 2);
    assert.match(await page.locator('.missed').first().textContent(), /notice/);
    console.log(`${engine} passed with fresh and cached templates`);
} finally {
    await browser.close();
}
