import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';

const [extension, url, output, report, baseline] = process.argv.slice(2);
const plainHtml = readFileSync(baseline, 'utf8');
const twig = extension.endsWith('twig');
const expected = twig ? { covered: 27, total: 36 } : { covered: 14, total: 20 };
const view = name => `app/catalog/resources/views/${name}.${extension}`;
const original = `modules/original/catalog/resources/views/footer.${extension}`;
const browser = await chromium.launch();

try {
    const page = await browser.newPage();
    for (const hits of [1, 2]) {
        const response = await page.goto(url);
        assert.equal(response.status(), 200);
        assert.equal(await response.text(), plainHtml, 'Coverage changed the standard Marko response');
        assert.equal(await page.locator('h1').textContent(), 'Tea & <Coffee>');
        const color = await page.locator('h1').evaluate(title => getComputedStyle(title).color);
        assert.equal(color, 'rgb(20, 70, 95)');
        assert.deepEqual(await page.locator('span').allTextContents(), ['Saturday', 'Sunday']);
        assert.equal(await page.locator('p').textContent(), '€5');
        assert.equal(await page.locator('footer').textContent(), 'Market');
        assert.equal(await page.locator('input').inputValue(), '€5');
        assert.equal(await page.locator('output').textContent(), 'Open today');
        if (twig) {
            assert.equal(await page.locator('aside').textContent(), extension === 'twig' ? 'Open today' : 'Welcome');
            assert.equal(await page.locator('small').textContent(), 'Market');
            assert.equal((await page.locator('h2').textContent()).trim(), 'MARKET HOURS');
            assert.deepEqual(await page.locator('time').allTextContents(), ['Open sat', 'Open sun']);
        }

        execFileSync(report, [output], { stdio: 'inherit' });
        const { files, totals } = JSON.parse(readFileSync(resolve(output, 'coverage-summary.json')));
        const paths = [view('footer'), view('index'), view('partial'), view('unused'), original];
        assert.deepEqual(files[view('partial')].lines, { 1: hits });
        const index = { 2: hits, 3: hits, 4: hits, 6: 0, 8: hits, 9: hits };
        index[twig ? 18 : 10] = hits;
        if (twig) {
            paths.push(view('hours'), view('details'));
            // The include() on line 8 executes, but the ternary skips the call on line 13.
            // Both include tags have their keyword on line 11.
            index[10] = hits;
            index[11] = hits;
            index[13] = 0;
            index[14] = hits;
            // Parenthesized calls still count only when executed.
            index[15] = hits;
            index[16] = hits;
            index[17] = 0;
            // The macro declaration named include is not a call to Twig's include function.
            assert.deepEqual(files[view('details')].lines, { 2: hits, 4: hits });
            // Count the original expressions, including folded captures, but never apply's generated print.
            assert.deepEqual(files[view('hours')].lines, {
                1: hits, 3: hits, 4: hits, 7: 2 * hits, 9: hits, 11: 4 * hits, 14: 0,
            });
        }
        assert.deepEqual(Object.keys(files).sort(), paths.sort());
        assert.deepEqual(files[view('index')].lines, index);
        assert.deepEqual(files[view('footer')].lines, { 1: hits, 2: hits, 3: 2 * hits });
        assert.deepEqual(files[view('unused')].lines, { 6: 0 });
        // The first elseif is false, the second is true, the third must never run.
        assert.deepEqual(files[original].lines, { 1: hits, 2: 0, 3: hits, 4: 0, 5: hits, 7: hits, 8: 0, 9: 0 });
        assert.deepEqual(totals, expected);
    }

    await page.goto(pathToFileURL(resolve(output, 'index.html')).href);
    assert.equal(await page.locator('header p').first().textContent(), `${expected.covered} / ${expected.total} executable lines covered`);
    assert.equal(await page.locator('.covered').count(), expected.covered);
    assert.equal(await page.locator('.missed').count(), expected.total - expected.covered);
    assert.equal(await page.locator('.missed').filter({ hasText: 'notice' }).count(), 3);
    console.log(`.${extension} passed with fresh and cached templates`);
} finally {
    await browser.close();
}
