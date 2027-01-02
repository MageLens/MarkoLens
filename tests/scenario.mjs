// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { digest } from '@magelens/core/istanbul-coverage/v1/artifacts';
import { readJson } from '@magelens/core/shared-coverage/v1/data';
import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { chromium } from '@playwright/test';

const [scenario, extension, url, output, report, baseline, ...queries] = process.argv.slice(2);
const twig = extension.endsWith('twig');
const email = scenario.startsWith('email-');
const repository = scenario.startsWith('repository.');
const clones = scenario.startsWith('clone');
const emailPartial = scenario === 'cache-id.latte' || scenario === 'boot.latte';
const cachePair = ['cache-page.latte', 'cache-email.latte', 'cache-same.latte'].includes(scenario);
const sameSourceText = scenario === 'cache-same.latte';
const cacheFile = scenario === 'cache-file.latte';
const directives = scenario === 'directives.latte';
const identity = scenario.endsWith('-first.twig');
const embeds = scenario.endsWith('embed.twig');
const nested = scenario === 'nested-embed.twig';
const block = scenario.startsWith('block-');
const macroBlock = scenario.startsWith('macro-block-');
const inlineMacros = scenario.startsWith('macro-inline-');
const dispatch = block || scenario.startsWith('macro-');
const reverse = scenario.endsWith('-filesystem.twig');
const owner = scenario === 'macro-owner.twig';
const coalesce = scenario === 'coalesce.twig';
const saved = scenario.startsWith('saved-');
const includes = scenario.startsWith('include-');
const imports = {
    'import-call.twig': { lines: [2, 3], calls: 1 },
    'import-only.twig': { lines: [2], calls: 0 },
    'import-twice.twig': { lines: [2, 4, 5], calls: 2 },
    'import-last.twig': { lines: [1, 3], calls: 1 },
}[scenario];
const expected = expectedTotals();
const view = name => `app/catalog/resources/views/${name}.${extension}`;
const original = `modules/original/catalog/resources/views/footer.${extension}`;

function expectedTotals() {
    if (saved) return { covered: 7, total: 25 };
    if (includes) return scenario === 'include-argument.twig' ? { covered: 4, total: 24 } : { covered: 19, total: 40 };
    if (coalesce) return { covered: 15, total: 36 };
    if (imports) return { covered: imports.lines.length + 1 + Number(imports.calls > 0), total: 22 + imports.lines.length };
    if (owner) return { covered: 6, total: 29 };
    if (block) return { covered: reverse ? 1 : 3, total: 26 };
    if (macroBlock) return { covered: reverse ? 3 : 4, total: 29 };
    if (inlineMacros) return { covered: 1, total: 25 };
    if (dispatch) return { covered: reverse ? 1 : 2, total: 25 };
    if (embeds) return { covered: nested ? 8 : 4, total: nested ? 29 : 25 };
    if (directives) return { covered: 27, total: 35 };
    if (!twig) return {
        covered: 14 + Number(email || repository || emailPartial || cachePair),
        total: 20 + Number(email || emailPartial || clones || cachePair || cacheFile),
    };
    return { covered: 27 + Number(email || repository || identity), total: 36 + Number(email || identity) };
}

function checkIncludes(pageText, hits) {
    const text = pageText.trim().replace(/\s+/g, ' ');
    const card = '<small>Market </small>';
    if (scenario === 'include-argument.twig') {
        assert.equal(text, card);
        checkIndex({ 2: 2 * hits, 4: hits, 5: 2 * hits }, { 1: 2 * hits }, expected);
        return;
    }
    assert.equal(text, [card, `<small>${card} </small>`, 'Market', 'Market', card, card, card, card, 'skipped'].join(' '));
    // The array access and direct function call also evaluate the defined test.
    const calls = { 5: 2, 8: 2, 11: 3, 14: 3, 16: 1, 19: 2, 22: 1, 25: 2, 28: 0 };
    const index = { 2: 12 * hits };
    let renders = 0;
    for (const [line, count] of Object.entries(calls)) {
        index[line - 1] = hits;
        index[line] = count * hits;
        renders += count * hits;
    }
    checkIndex(index, { 1: renders }, expected);
}

function checkMacros(pageText, hits) {
    const text = pageText.trim().replace(/\s+/g, ' ');
    if (coalesce) {
        assert.equal(text, '<small>Market</small> <b>Market</b> Market Market Market Market Market defined fallback');
        // Twig evaluates the non-null left operand twice. The defined test only checks existence.
        checkIndex({
            2: hits, 4: hits, 5: 3 * hits, 6: hits, 7: hits, 8: hits,
            9: hits, 10: hits, 11: hits, 12: hits,
        }, { 1: 2 * hits, 2: 2 * hits, 3: 2 * hits, 4: hits, 5: 2 * hits, 6: 0 }, expected);
        return;
    }
    const cards = Array(imports.calls).fill('<small>Market</small>');
    assert.equal(text, (scenario === 'import-last.twig' ? ['Market', ...cards] : [...cards, 'Market']).join(' '));
    const index = Object.fromEntries(imports.lines.map(line => [line, hits]));
    checkIndex(index, { 2: imports.calls * hits, 4: hits }, expected);
}

function checkDispatch(pageText, hits, failures) {
    const text = pageText.trim().replace(/\s+/g, ' ');
    assert.equal(text, '<small>Preview</small> <h1>Market</h1>' + (owner ? ' MarketMarket <small>Preview</small>' : ''));
    // A failed call reaches the nested print but never reaches the heading.
    const calls = hits + failures;
    const inner = reverse ? calls : 0;
    const outer = reverse ? 0 : calls;
    const title = reverse ? 0 : hits;
    let index = { 2: inner, 5: outer, 6: title };
    if (block) index = { 1: outer, 3: inner, 6: outer, 7: title };
    if (macroBlock) index = { 3: inner, 5: outer, 6: outer, 7: inner, 8: inner, 11: outer, 12: title };
    if (inlineMacros) index = { 1: inner, 2: title, 3: 0 };
    if (owner) Object.assign(index, { 7: hits, 8: 4 * hits, 9: hits, 10: 2 * hits });
    checkIndex(index, { 2: 0, 4: 0 }, expected);
}

function checkEmbeds(pageText, hits) {
    const title = hits === 1 ? 'Market' : 'Sold out';
    assert.equal(pageText.trim().replace(/\s+/g, ' '), nested ? `${title} Market Sold out` : title);
    const index = { 1: hits, 3: hits, 4: 1, 6: hits - 1 };
    // The panel runs once in the page and once through renderBlock().
    if (nested) Object.assign(index, { 11: 2 * hits, 13: 2 * hits, 15: 2 * hits, 18: 2 * hits });
    // The parent block is overridden in every render. Neither preview counts.
    checkIndex(index, { 1: 0 }, { ...expected, covered: expected.covered - (2 - hits) });
}

function checkIndex(index, details, expectedTotals, footer = { 1: 0, 2: 0, 3: 0 }, partial = 0) {
    execFileSync(report, [output], { stdio: 'inherit' });
    const { files, totals } = readJson(resolve(output, 'coverage-summary.json'));
    assert.deepEqual(Object.fromEntries(Object.entries(files).map(([path, file]) => [path, file.lines])), {
        [view('index')]: index,
        [view('details')]: details,
        [view('footer')]: footer,
        [view('hours')]: { 1: 0, 3: 0, 4: 0, 7: 0, 9: 0, 11: 0, 14: 0 },
        [view('partial')]: { 1: partial },
        [view('unused')]: { 6: 0 },
        [original]: { 1: 0, 2: 0, 3: 0, 4: 0, 5: 0, 7: 0, 8: 0, 9: 0 },
    });
    assert.deepEqual(totals, expectedTotals);
}

const browser = await chromium.launch({ executablePath: process.env.CHROME_FOR_TESTING });

try {
    const page = await browser.newPage();
    let footerRenders = 0;
    let alternateRenders = 0;
    let mailRenders = 0;
    let failures = 0;
    let fromCalls = 0;
    for (const [offset, query] of queries.entries()) {
        const hits = offset + 1;
        const params = new URLSearchParams(query);
        if (!params.has('ordinary')) alternateRenders++;
        if (params.has('mail')) mailRenders++;
        // Controller renders use an empty days list. Only the page runs the loop body.
        footerRenders += 1 + (params.has('switch') ? 2 : 0) + Number(params.has('direct'));
        const response = await page.goto(url + query);
        assert.equal(response.status(), 200);
        const plainHtml = readFileSync(resolve(baseline, `${offset}.html`), 'utf8');
        assert.equal(await response.text(), plainHtml, 'Coverage changed the standard Marko response');
        if (scenario === 'twig') {
            const endpoint = url + '/__markolens/javascript';
            const accepted = () => page.waitForResponse(r => r.url() === endpoint && r.status() === 204);
            if (offset === 0) {
                await page.evaluate(() => { window.browserFetch = window.fetch; });
                await Promise.all([accepted(), page.addScriptTag({ url: url + '/hoist.js' })]);
                assert.equal(await page.evaluate(() => window.hoistedCalls), 0, 'Upload ran a hoisted fetch');
                await page.evaluate(() => { window.fetch = window.browserFetch; });
            }
            const [, binding] = await Promise.all([accepted(), page.evaluate(async () => (await import('/wrapper.js')).crypto)]);
            assert.equal(binding, null);
            const [initial] = await Promise.all([accepted(), page.addScriptTag({ url: url + '/fee.js?version=1' })]);
            const [, cost] = await Promise.all([accepted(), page.evaluate(() => window.addFee(0, 5))]);
            assert.equal(cost, 6);
            assert.equal(await page.evaluate(() => window.fetchCalls), 0, 'Coverage uploads ran the fetch wrapper');
            assert.equal(await page.evaluate(() => window.stringifyCalls), 0, 'Coverage uploads ran the JSON wrapper');
            await Promise.all([accepted(), page.evaluate(() => JSON.stringify([1]))]);
            assert.equal(await page.evaluate(() => window.stringifyCalls), 1, 'Expected only the application serialization');
            await Promise.all([accepted(), page.evaluate(() => fetch('/catalog.css').then(r => r.text()))]);
            assert.equal(await page.evaluate(() => window.fetchCalls), 1, 'Expected only the application fetch');
            const request = initial.request();
            const headers = { 'X-MarkoLens': request.headers()['x-markolens'] };
            const sample = JSON.parse(request.postData());
            const replay = data => page.request.post(endpoint, { headers, data }).then(response => response.status());
            // A late duplicate must neither overwrite newer counts nor add an extra hit.
            assert.equal(await replay(sample), 204);
            assert.equal(await replay({ ...sample, file: 'public/unknown.js' }), 400);
            assert.equal(await replay({ ...sample, counters: [] }), 400);
            assert.equal(await replay({ ...sample, counters: sample.counters.map(() => -1) }), 400);
            assert.equal((await page.request.post(endpoint, { data: sample })).status(), 403);
        }
        if (saved) {
            assert.equal(plainHtml.trim().replace(/\s+/g, ' '), '<small>Market</small> <footer>Market</footer>');
            if (params.has('from')) fromCalls++;
            checkIndex({ 1: hits, 3: fromCalls, 4: fromCalls, 7: hits - fromCalls }, { 2: 0, 4: 0 },
                { ...expected, covered: fromCalls ? 7 : 4 }, { 2: hits, 4: fromCalls }, hits);
            continue;
        }
        if (includes) {
            checkIncludes(plainHtml, hits);
            continue;
        }
        if (coalesce || imports) {
            checkMacros(plainHtml, hits);
            continue;
        }
        if (dispatch) {
            if (params.has('error')) failures++;
            checkDispatch(plainHtml, hits, failures);
            continue;
        }
        if (embeds) {
            checkEmbeds(plainHtml, hits);
            continue;
        }
        assert.equal(await page.locator('h1').textContent(), 'Tea & <Coffee>');
        const color = await page.locator('h1').evaluate(title => getComputedStyle(title).color);
        assert.equal(color, 'rgb(20, 70, 95)');
        assert.deepEqual(await page.locator('span').allTextContents(), ['Saturday', 'Sunday']);
        assert.equal(await page.locator('p').textContent(), '€5');
        assert.equal(await page.locator('footer').textContent(), 'Market');
        assert.equal(await page.locator('input').inputValue(), '€5');
        const outputText = await page.locator('output').textContent();
        if (directives) {
            assert.equal(outputText.replace(/\s+/g, ' '),
                '<div title="Open today"> <span class="Open today">Hello</span> </div> '.repeat(2)
                + '<i>Open today</i> <em>2</em> <em>3</em> <em>1</em> <em>2</em> <em>3</em> '
                + '<strong title="A &amp; B">Open today</strong> <strong title="A &amp; B">Open today</strong>');
        } else {
            const emailOutput = cachePair && !sameSourceText && params.has('mail');
            assert.equal(outputText, emailOutput ? 'Email Open today' : 'Open today');
        }
        if (twig) {
            assert.equal(await page.locator('aside').textContent(), scenario === 'twig' ? 'Open today' : 'Welcome');
            assert.equal(await page.locator('small').textContent(), 'Market');
            assert.equal((await page.locator('h2').textContent()).trim(), 'MARKET HOURS');
            assert.deepEqual(await page.locator('time').allTextContents(), ['Open sat', 'Open sun']);
            if (identity) {
                const name = scenario.endsWith('marko-first.twig') ? 'catalog::footer' : 'footer.twig';
                assert.equal(await page.locator('footer').getAttribute('data-source'), name);
                assert.equal(await page.locator('#preview').textContent(),
                    `${name}|<footer data-source="${name}">Preview</footer>|${name}`);
            }
        }

        execFileSync(report, [output], { stdio: 'inherit' });
        const { files, totals } = readJson(resolve(output, 'coverage-summary.json'));
        const paths = [view('footer'), view('index'), view('partial'), view('unused'), original];
        if (email) {
            paths.push(view('unused.email'));
            const line = scenario.startsWith('email-lines.') ? 1 : 6;
            assert.deepEqual(files[view('unused.email')].lines, { [line]: alternateRenders });
        }
        if (emailPartial || clones || cachePair || cacheFile) {
            paths.push(view('partial.email'));
            const count = emailPartial ? hits : cachePair ? mailRenders : 0;
            assert.deepEqual(files[view('partial.email')].lines, { [sameSourceText ? 1 : 2]: count });
        }
        if (directives) {
            // Loop headers count once per entry. Line 11 evaluates two omitted attributes
            // and one print. Line 26 evaluates a loop, two attributes and two prints.
            assert.deepEqual(files[view('partial')].lines, {
                2: hits, 3: 2 * hits, 4: 2 * hits, 7: hits, 8: 0, 10: hits, 11: 3 * hits,
                13: hits, 14: hits, 15: 2 * hits, 18: hits, 19: hits, 20: 3 * hits,
                23: hits, 24: 0, 26: 5 * hits,
            });
        } else {
            const count = cachePair ? hits - mailRenders : scenario === 'clone-both.latte' ? 2 * hits : hits;
            assert.deepEqual(files[view('partial')].lines, { 1: count });
        }
        const index = { 2: hits, 3: hits, 4: hits, 6: 0, 8: hits, 9: hits };
        index[twig ? 18 : 10] = hits;
        if (identity) index[19] = hits;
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
        assert.deepEqual(files[view('footer')].lines, {
            1: identity ? (scenario.startsWith('inline-') ? 3 : 2) * hits : footerRenders,
            2: footerRenders, 3: 2 * hits,
        });
        assert.deepEqual(files[view('unused')].lines, { 6: 0 });
        // The first elseif is false, the second is true, the third must never run.
        const extra = repository ? alternateRenders : 0;
        assert.deepEqual(files[original].lines, { 1: hits + extra, 2: extra, 3: hits, 4: 0, 5: hits, 7: hits, 8: 0, 9: 0 });
        assert.deepEqual(totals, cachePair && hits === 1 ? { covered: 14, total: 21 } : expected);
    }

    // Browse the exported Core report from disk, including all its local assets.
    const summary = readJson(resolve(output, 'coverage-summary.json'));
    const { php, javascript } = summary;
    assert.ok(php.totals.covered > 0 && php.totals.total >= php.totals.covered);
    assert.ok(Object.values(php.files['app/catalog/src/Controller/CatalogController.php'].lines).includes(1));
    assert.ok(Object.keys(php.files).every(name => name.startsWith('app/') || name.startsWith('modules/')));
    if (scenario === 'twig') {
        assert.deepEqual(php.files['app/catalog/Archive.php'].lines, { 1: 0 });
        assert.deepEqual(Object.keys(javascript.files).sort(), ['public/fee.js', 'public/hoist.js', 'public/offline.mjs', 'public/wrapper.js']);
        assert.deepEqual(javascript.totals, { covered: 14, total: 19 });
        assert.deepEqual(javascript.files['public/hoist.js'].lines, { 1: 1, 3: 0, 4: 0 });
        assert.deepEqual(javascript.files['public/wrapper.js'].metrics.Branches, { covered: 2, total: 4 });
        assert.deepEqual(javascript.files['public/offline.mjs'].lines, { 1: 0 });
        assert.deepEqual(javascript.files['public/fee.js'].metrics, {
            Statements: { covered: 2, total: 2 }, Functions: { covered: 1, total: 1 }, Branches: { covered: 0, total: 0 }
        });
        assert.deepEqual(javascript.files['public/fee.js'].lines, { 1: 2 * queries.length });
    } else {
        assert.deepEqual(javascript.totals, { covered: 0, total: 0 });
    }
    const files = { ...summary.files, ...php.files, ...javascript.files };
    const indexUrl = pathToFileURL(resolve(output, 'index.html')).href;
    await page.goto(indexUrl);
    assert.equal(await page.locator('#coverage-data').count(), 1, 'Expected the Core directory browser');
    const data = JSON.parse(await page.locator('#coverage-data').textContent());
    assert.equal(data.schemaVersion, 1);
    assert.deepEqual(data.files.map(file => file.path).sort(), Object.keys(files).sort());
    const pages = readdirSync(resolve(output, 'combined')).filter(name => /^source-\d+\.html$/.test(name));
    assert.deepEqual(pages.map(name => 'combined/' + name).sort(), data.files.map(file => file.href).sort(),
        'An earlier export left stale template sources');
    assert.ok((await page.locator('#by-language').textContent()).includes(`${expected.covered} / ${expected.total}`));
    const total = data.files.reduce((sum, file) => sum + file.total, 0);
    const covered = data.files.reduce((sum, file) => sum + file.covered, 0);
    assert.ok((await page.locator('#summary').textContent()).includes(`${covered} / ${total}`));
    assert.equal(await page.locator('link[rel="stylesheet"]').getAttribute('href'), 'combined/report.css');
    assert.ok(readFileSync(resolve(output, 'combined/php-code-coverage.LICENSE'), 'utf8').length > 0);

    await page.getByLabel('Search paths').fill('unused');
    await page.getByRole('link', { name: view('unused'), exact: true }).click();
    assert.equal(await page.locator('#L6').getAttribute('data-state'), 'uncovered');
    await page.getByRole('link', { name: 'Coverage report' }).click();
    await page.getByLabel('Search paths').fill(extension);
    await page.getByLabel('Sort by').selectOption('ascending');
    const firstUncovered = coalesce || imports || includes ? 'footer' : embeds || dispatch || saved ? 'details'
        : clones || cacheFile ? 'partial.email' : 'unused';
    assert.equal(await page.locator('#entries a').first().textContent(), view(firstUncovered));

    let missedNotices = 0;
    for (const { path, href } of data.files) {
        if (!summary.files[path] && scenario !== 'twig') continue;
        const source = readFileSync(resolve(baseline, 'fixture', path), 'utf8');
        assert.equal(files[path].sha256, digest(source), path);
        const lastLine = source.replace(/\n$/, '').split('\n').length;
        for (const line of Object.keys(files[path].lines)) {
            assert.ok(line >= 1 && line <= lastLine, `Invalid source line ${path}:${line}`);
        }
        await page.goto(new URL(href, indexUrl).href);
        assert.equal(await page.locator('h1').textContent(), path);
        const lines = await page.locator('table.source tr.line').evaluateAll(rows => Object.fromEntries(
            rows.filter(row => row.querySelector('.hit-count').textContent !== '').map(row => [
                row.id.slice(1), [Number(row.querySelector('.hit-count').textContent), row.dataset.state],
            ])
        ));
        assert.deepEqual(lines, Object.fromEntries(Object.entries(files[path].lines).map(([line, hits]) =>
            [line, [hits, hits ? 'covered' : 'uncovered']])));
        if (summary.files[path]) missedNotices += await page.locator('tr.line.uncovered').filter({ hasText: 'notice' }).count();
        assert.equal(await page.locator('td.code input').count(), 0, 'Source HTML must be escaped');
    }
    assert.equal(missedNotices, repository || dispatch || coalesce || imports || includes || saved ? 2 : 3);
    console.log(`.${scenario} passed with fresh and cached templates`);
} finally {
    await browser.close();
}
