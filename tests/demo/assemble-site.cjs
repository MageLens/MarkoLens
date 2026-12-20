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
    const total = engine === 'twig' ? 22 : 21;
    assert.deepEqual(summary.totals, { covered: total, total });
    assert.deepEqual(summary.php.totals, { covered: 104, total: 148 });
    const php = summary.php.files;
    assert.equal(Object.keys(php).length, 14);
    for (const name of Object.keys(php)) {
        assert.match(name, /^(app\/example\/src|vendor\/marko\/admin-panel)\/.+\.php$/);
    }
    const login = php['vendor/marko/admin-panel/src/Controller/LoginController.php'].lines;
    assert.equal(login[81], 1);
    assert.equal(login[90], 0);
    assert.ok(Object.values(php['app/example/src/DraftWidget.php'].lines).includes(1));

    assert.deepEqual(Object.keys(summary.javascript.files), ['public/drafts.js']);
    const script = summary.javascript.files['public/drafts.js'];
    assert.deepEqual(summary.javascript.totals, { covered: 13, total: 14 });
    assert.deepEqual(script.metrics, {
        Statements: summary.javascript.totals, Functions: { covered: 2, total: 2 }, Branches: { covered: 5, total: 6 }
    });
    assert.equal(script.lines[3], 4); // Four dashboard views across three authenticated journeys.
    assert.equal(script.lines[9], 2); // Enter a query and clear it.
    assert.equal(script.lines[16], 0);
    const all = { ...summary.files, ...php, ...summary.javascript.files };
    assert.deepEqual(data.files.map(file => file.path).sort(), Object.keys(all).sort());
    for (const { path: name, href, covered, total: count } of data.files) {
        assert.match(href, /^combined\/source-\d+\.html$/);
        const source = read(href);
        assert.ok(source.includes(`<h1>${name}</h1>`), href);
        const { sha256, lines } = all[name];
        assert.match(sha256, /^[0-9a-f]{64}$/);
        assert.equal(count, Object.keys(lines).length);
        assert.equal(covered, Object.values(lines).filter(Boolean).length);
        for (const [line, hits] of Object.entries(lines)) {
            assert.ok(Number.isSafeInteger(hits) && hits >= 0);
            const state = hits ? 'covered' : 'uncovered';
            assert.ok(source.includes(`id="L${line}" class="line ${state}"`), `${name}:${line}`);
        }
    }
    for (const [key, scope] of [['template', summary], ['php', summary.php], ['js', summary.javascript]]) {
        const link = `combined/language-${key}.html`;
        assert.ok(overview.includes(`href="${link}"`));
        const page = read(link);
        const view = JSON.parse(page.match(/<script type="application\/json" id="coverage-data">(.+?)<\/script>/)[1]);
        assert.deepEqual(view.files.map(file => file.path).sort(), Object.keys(scope.files).sort());
        const hits = key === 'js' ? script.counters.filter(unit => unit.kind === 'Statement').map(unit => unit.hits)
            : Object.values(scope.files).flatMap(file => Object.values(file.lines));
        assert.deepEqual(scope.totals, { covered: hits.filter(Boolean).length, total: hits.length });
    }
    for (const asset of ['tree.js', 'report.css', 'index.html', 'marko-templates.LICENSE', 'marko-admin-panel.LICENSE']) {
        assert.ok(read('combined/' + asset).length > 0, asset);
    }
    return summary;
}

const percent = ({ covered, total }) => (100 * covered / total).toFixed(2) + '%';

function badge (output, name, label, metric) {
    const value = percent(metric);
    const width = Math.max(82, 16 + 7 * label.length);
    const color = metric.covered / metric.total >= 0.9 ? '#146c58' : '#98580a';
    fs.writeFileSync(path.join(output, name + '.svg'), `<svg xmlns="http://www.w3.org/2000/svg" width="${width + 67}" height="20" role="img" aria-label="${label} ${value}">
<rect width="${width + 67}" height="20" rx="3" fill="#334155"/><path fill="${color}" d="M${width} 0h64q3 0 3 3v14q0 3-3 3h-64z"/>
<g fill="white" text-anchor="middle" font-family="Verdana,sans-serif" font-size="11"><text x="${width / 2}" y="14">${label}</text><text x="${width + 33}" y="14">${value}</text></g></svg>\n`);
}

function assemble (input, output, revision) {
    assert.match(revision, /^[0-9a-f]{40}$/);
    const samples = fs.readFileSync(path.join(__dirname, '../../compose/demo/samples.commit'), 'utf8').trim();
    assert.match(samples, /^[0-9a-f]{40}$/);
    const reportRequire = require('node:module').createRequire(path.resolve(__dirname, '../../compose/report/package.json'));
    const { verifyRegressions } = reportRequire('@magelens/core/browser-runner/v1');
    const sections = [];
    let shared;
    for (const [engine, label] of Object.entries(engines)) {
        const links = [];
        let baseline;
        for (const [runner, title] of Object.entries(runners)) {
            const name = `${engine}-${runner}`;
            const directory = path.join(input, name);
            if (runner === 'cypress') {
                verifyRegressions(JSON.parse(fs.readFileSync(path.join(directory, 'cypress-runner-results.json'), 'utf8')));
            }
            const summary = verifyReport(directory, engine);
            if (baseline) assert.deepEqual(summary, baseline, `Runner coverage differs for ${engine}`);
            baseline = summary;
            fs.cpSync(directory, path.join(output, name), { recursive: true, force: false, errorOnExist: true });
            links.push(`<a href="${name}/index.html">${title} report <span aria-hidden="true">→</span></a>`);
        }
        const { php, javascript } = baseline;
        if (shared) assert.deepEqual({ php, javascript }, shared, 'PHP or JavaScript differs between engines');
        shared = { php, javascript };
        const measures = [['PHP lines', php.totals], ['JavaScript statements', javascript.totals], [label + ' lines', baseline.totals]];
        const metrics = measures.map(([name, value]) => `<div><dt>${name}</dt><dd>${value.covered}/${value.total} <strong>${percent(value)}</strong></dd></div>`).join('');
        sections.push(`<section><h2>${label}</h2><dl>${metrics}</dl>
            <nav aria-label="${label} reports">${links.join('')}</nav></section>`);
        badge(output, engine, label + ' lines', baseline.totals);
    }
    badge(output, 'php', 'PHP lines', shared.php.totals);
    badge(output, 'js', 'JavaScript statements', shared.javascript.totals);
    fs.writeFileSync(path.join(output, 'index.html'), `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>MarkoLens demo reports</title><link rel="stylesheet" href="twig-cypress/combined/report.css">
<style>
main{max-width:62rem;margin:5vh auto;padding:1.5rem}article{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,23rem),1fr));gap:1.5rem;margin:2rem 0}
section{padding:1.5rem;border:1px solid var(--border);border-radius:var(--radius)}h2{margin-top:0}dl div{display:flex;flex-wrap:wrap;justify-content:space-between;gap:.3rem 1rem;margin:1rem 0}dd{margin:0;font-variant-numeric:tabular-nums}strong{display:inline-block;text-align:right;min-width:5rem}
nav a{display:flex;justify-content:space-between;border-top:1px solid var(--border);padding:.8rem 0}footer{margin-top:2rem;color:var(--text-muted)}
</style></head>
<body><main><h1>MarkoLens demo reports</h1>
<p>Four browser tests exercise Marko Admin Panel 0.18.0. They check guest redirection, menu permissions, a one-time sign-in notice and a filter for article drafts.</p>
<article>${sections.join('')}</article>
<p>Follow a sign-in through <code>LoginController.php</code> and <code>dashboard/index</code>. The sample widget loads <code>drafts.js</code>. Its filter runs twice, leaving the empty result message uncovered.</p>
<footer><a href="https://github.com/MageLens/MarkoLens/tree/${revision}">MarkoLens ${revision.slice(0, 7)}</a> ·
<a href="https://github.com/MageLens/MarkoSampleTests/tree/${samples}/Test">Sample tests ${samples.slice(0, 7)}</a></footer>
</main></body></html>\n`);
}

if (require.main === module) assemble(...process.argv.slice(2));
module.exports = { verifyReport, assemble };
