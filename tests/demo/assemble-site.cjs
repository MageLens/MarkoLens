// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const engines = { twig: 'Twig', latte: 'Latte' };
const runners = { cypress: 'Cypress', playwright: 'Playwright' };
const templates = ['auth/login', 'dashboard/index', 'layout/base', 'partials/flash', 'partials/sidebar'];

function verifyReport (directory, engine) {
    const read = name => fs.readFileSync(path.join(directory, name), 'utf8');
    const summary = JSON.parse(read('coverage-summary.json'));
    const overview = read('index.html');
    const data = JSON.parse(overview.match(/<script type="application\/json" id="coverage-data">(.+?)<\/script>/)[1]);
    const files = templates.map(name => `vendor/marko/admin-panel-${engine}/resources/views/${name}.${engine}`);
    assert.deepEqual(Object.keys(summary.files).sort(), files);
    assert.deepEqual(data.files.map(file => file.path).sort(), files);
    const total = engine === 'twig' ? 22 : 21;
    assert.deepEqual(summary.totals, { covered: total - 3, total });
    let measured = 0;
    for (const { path: name, href, covered, total: count } of data.files) {
        assert.match(href, /^combined\/source-\d+\.html$/);
        const source = read(href);
        assert.ok(source.includes(`<h1>${name}</h1>`), href);
        const { sha256, lines } = summary.files[name];
        assert.match(sha256, /^[0-9a-f]{64}$/);
        assert.ok(count > 0);
        assert.equal(count, Object.keys(lines).length);
        const missed = [];
        for (const [line, hits] of Object.entries(lines)) {
            assert.ok(Number.isSafeInteger(hits) && hits >= 0);
            if (!hits) missed.push(Number(line));
            const state = hits ? 'covered' : 'uncovered';
            assert.ok(source.includes(`id="L${line}" class="line ${state}"`), `${name}:${line}`);
        }
        // Only the optional widget loop and its output should remain uncovered.
        const widgets = engine === 'twig' ? [12, 14, 15] : [11, 13, 14];
        assert.deepEqual(missed, name === files[1] ? widgets : []);
        assert.equal(covered, count - missed.length);
        measured += count;
    }
    assert.equal(measured, total);
    for (const asset of ['tree.js', 'report.css', 'index.html', 'marko-templates.LICENSE']) {
        assert.ok(read('combined/' + asset).length > 0, asset);
    }
    return summary;
}

function assemble (input, output, revision) {
    assert.match(revision, /^[0-9a-f]{40}$/);
    const samples = fs.readFileSync(path.join(__dirname, '../../compose/demo/samples.commit'), 'utf8').trim();
    assert.match(samples, /^[0-9a-f]{40}$/);
    const sections = [];
    for (const [engine, label] of Object.entries(engines)) {
        const links = [];
        let baseline;
        for (const [runner, title] of Object.entries(runners)) {
            const name = `${engine}-${runner}`;
            const directory = path.join(input, name);
            const summary = verifyReport(directory, engine);
            if (baseline) assert.deepEqual(summary, baseline, `Runner coverage differs for ${engine}`);
            baseline = summary;
            fs.cpSync(directory, path.join(output, name), { recursive: true, force: false, errorOnExist: true });
            links.push(`<a href="${name}/index.html">${title} report <span aria-hidden="true">→</span></a>`);
        }
        const { covered, total } = baseline.totals;
        const percent = (100 * covered / total).toFixed(2) + '%';
        sections.push(`<section><h2>${label}</h2><strong>${percent}</strong>
            <p>${covered} of ${total} executable lines covered</p>
            <nav aria-label="${label} reports">${links.join('')}</nav></section>`);
        fs.writeFileSync(path.join(output, engine + '.svg'), `<svg xmlns="http://www.w3.org/2000/svg" width="145" height="20" role="img" aria-label="${label} lines ${percent}">
<rect width="145" height="20" rx="3" fill="#334155"/><path fill="#146c58" d="M82 0h60q3 0 3 3v14q0 3-3 3H82z"/>
<g fill="white" text-anchor="middle" font-family="Verdana,sans-serif" font-size="11"><text x="41" y="14">${label} lines</text><text x="113" y="14">${percent}</text></g></svg>\n`);
    }
    fs.writeFileSync(path.join(output, 'index.html'), `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>MarkoLens demo reports</title><link rel="stylesheet" href="twig-cypress/combined/report.css">
<style>
main{max-width:52rem;margin:5vh auto;padding:1.5rem}article{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1.5rem;margin:2rem 0}
section{padding:1.5rem;border:1px solid var(--border);border-radius:var(--radius)}h2{margin-top:0}strong{font-size:2rem;font-variant-numeric:tabular-nums}
nav a{display:flex;justify-content:space-between;border-top:1px solid var(--border);padding:.8rem 0}footer{margin-top:2rem;color:var(--text-muted)}
</style></head>
<body><main><h1>MarkoLens demo reports</h1>
<p>Three browser tests exercise Marko Admin Panel 0.18.0. They check guest redirection, menu permissions and a one-time sign-in notice.</p>
<article>${sections.join('')}</article>
<p>Open <code>dashboard/index</code> in either report. The tests render the dashboard without widgets, leaving three lines uncovered. In <code>partials/flash</code>, the message appears once per sign-in and disappears on reload.</p>
<footer><a href="https://github.com/MageLens/MarkoLens/tree/${revision}">MarkoLens ${revision.slice(0, 7)}</a> ·
<a href="https://github.com/MageLens/MarkoSampleTests/tree/${samples}/Test">Sample tests ${samples.slice(0, 7)}</a></footer>
</main></body></html>\n`);
}

if (require.main === module) assemble(...process.argv.slice(2));
module.exports = { verifyReport, assemble };
