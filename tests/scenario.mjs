import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';

const [extension, url, output, report] = process.argv.slice(2);
const view = name => `app/catalog/resources/views/${name}.${extension}`;
const original = `modules/original/catalog/resources/views/footer.${extension}`;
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
        assert.equal(await page.locator('input').inputValue(), '€5');

        execFileSync(report, [output], { stdio: 'inherit' });
        const { files, totals } = JSON.parse(readFileSync(resolve(output, 'coverage-summary.json')));
        assert.deepEqual(Object.keys(files).sort(), [view('footer'), view('index'), view('unused'), original]);
        assert.deepEqual(files[view('index')].lines, { 2: hits, 3: hits, 4: hits, 6: 0, 8: hits, 9: hits });
        assert.deepEqual(files[view('footer')].lines, { 1: hits, 2: hits, 3: 2 * hits });
        assert.deepEqual(files[view('unused')].lines, { 6: 0 });
        // The first elseif is false, the second is true, the third must never run.
        assert.deepEqual(files[original].lines, { 1: hits, 2: 0, 3: hits, 4: 0, 5: hits, 7: hits, 8: 0, 9: 0 });
        assert.deepEqual(totals, { covered: 12, total: 18 });
    }

    await page.goto(pathToFileURL(resolve(output, 'index.html')).href);
    assert.match(await page.locator('body').textContent(), /12 \/ 18/);
    assert.equal(await page.locator('.covered').count(), 12);
    assert.equal(await page.locator('.missed').count(), 6);
    assert.match(await page.locator('.missed').first().textContent(), /notice/);
    console.log(`.${extension} passed with fresh and cached templates`);
} finally {
    await browser.close();
}
