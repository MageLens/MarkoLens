// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { readSync, writeFileSync } = require('node:fs');
const core = require('@magelens/core/shared-coverage/v1');
const { mergeCoverage } = require('@magelens/core/istanbul-coverage/v1');

const output = process.argv[2] ?? '/output';
const input = lines();
const { files, php, javascript, sources, scope } = JSON.parse(input.next().value);
const baseline = JSON.parse(input.next().value);
// The browser and the report use app-relative names. Core checks absolute
// Istanbul paths against the source root used by the web container.
const absolute = path => '/app/' + path;
const inventory = {};
for (const [path, data] of Object.entries(baseline)) {
    if (data.path !== path) throw new Error('Unexpected Istanbul path ' + path);
    inventory[absolute(path)] = { ...data, path: absolute(path) };
}
const { all: merged } = mergeCoverage({
    runId: scope.run, scope, sourceRoot: '/app', baseline: inventory, inputs: snapshots()
});
const listing = [];
const rows = [];
const scripts = {};
const guide = [
    'PHP counts executable lines. JavaScript statements and template expressions count on their starting lines.',
    'Each source line counts once. Directory totals include every file below the directory.'
];
const lineMap = file => ({
    lines: new Map(Object.entries(file.lines).map(([number, hits]) => [Number(number), { hits }]))
});
const metricCell = ({ covered, total }) => ({ metric: core.metric(covered, total) });
const heading = label => ({ label, span: 3 });

// Core consumes a synchronous iterable. Read one document at a time even for large bundles.
function* lines () {
    const buffer = Buffer.alloc(65536);
    const decoder = new TextDecoder();
    let pending = '';
    let size;
    while ((size = readSync(0, buffer)) !== 0) {
        const chunk = decoder.decode(buffer.subarray(0, size), { stream: true }).split('\n');
        chunk[0] = pending + chunk[0];
        pending = chunk.pop();
        yield* chunk;
    }
    if (pending || decoder.decode()) throw new Error('Incomplete coverage input');
}

function* snapshots () {
    for (const line of input) {
        const [path, counters] = JSON.parse(line);
        const data = baseline[path];
        if (data?.path !== path) throw new Error('Missing Istanbul inventory for ' + path);
        // Share the source locations and restore counters in the order used by observe.cjs.
        const { s, f, b } = structuredClone({ s: data.s, f: data.f, b: data.b });
        let index = 0;
        for (const group of [s, f, ...Object.values(b)]) {
            for (const key of Object.keys(group)) group[key] = counters[index++];
        }
        if (index !== counters.length) throw new Error('Unexpected Istanbul counter map for ' + path);
        yield { [absolute(path)]: { ...data, path: absolute(path), s, f, b } };
    }
}

function counterTable (counters) {
    if (!counters?.length) return '';
    const content = core.render('table', {
        headings: ['Unit', 'Name', 'Original location', 'Hits'].map(label => ({ label })),
        rows: counters.map(({ kind, label, line, column, hits }) => ({
            heading: { label: kind },
            cells: [{ text: label }, { text: line ? [line, column].filter(Boolean).join(':') : 'Unmapped',
                href: line ? '#L' + line : undefined }, { text: hits }]
        }))
    });
    return core.render('details', { title: 'Executable units', content });
}

function writeSource (entry, { lines, metrics, counters }) {
    const parts = entry.path.split('/');
    const counts = { ...metrics, Lines: entry };
    const table = core.render('table', {
        headings: [{ label: 'Name', className: 'name' }, ...Object.keys(counts).map(heading)],
        rows: [{ heading: { label: 'Total' }, cells: Object.values(counts).map(metricCell) }]
    });
    core.writePage(output, 'combined/' + entry.href, {
        title: entry.path, heading: parts.at(-1), style: 'report.css',
        breadcrumbs: [
            { label: 'Coverage report', href: '../index.html#by-directory' },
            { label: 'Project root', href: 'index.html' },
            ...parts.slice(0, -1).map((label, index) => ({
                label, href: 'index.html#' + encodeURIComponent(parts.slice(0, index + 1).join('/'))
            }))
        ],
        body: table + core.renderSource(sources[entry.path], lines) + counterTable(counters)
    });
}

function directory (entries, embedded = false) {
    return core.renderDirectory({
        embedded, guide, directories: [...core.hierarchy.directoryTotals(entries).values()],
        files: embedded ? entries.map(file => ({ ...file, href: 'combined/' + file.href })) : entries
    });
}

function writeListing (name, title, intro, entries) {
    core.writePage(output, 'combined/' + name, {
        title, style: 'report.css', scripts: ['tree.js'],
        breadcrumbs: [{ label: 'Coverage report', href: '../index.html' }],
        body: core.render('overview', { intro }) + directory(entries)
    });
}

function language (key, label, scope, intro) {
    const entries = [];
    const totals = { covered: 0, total: 0 };
    for (const [path, file] of Object.entries(scope)) {
        const view = key === 'js' ? core.adapters.javascript(merged.fileCoverageFor(absolute(path)).data) : lineMap(file);
        if (view.unmapped) throw new Error('JavaScript statements lack source locations in ' + path);
        const entry = {
            path, extension: key === 'template' ? 'html' : key, href: 'source-' + (listing.length + 1) + '.html',
            ...core.hierarchy.lineTotals(view.lines)
        };
        // All directories link to the same copy of the original source.
        writeSource(entry, view);
        listing.push(entry);
        entries.push(entry);
        const metric = view.metrics?.Statements ?? entry;
        totals.covered += metric.covered;
        totals.total += metric.total;
        if (key === 'js') scripts[path] = {
            sha256: file.sha256,
            lines: Object.fromEntries([...view.lines].map(([line, unit]) => [line, unit.hits])),
            metrics: view.metrics, counters: view.counters
        };
    }
    const name = 'language-' + key + '.html';
    if (entries.length) writeListing(name, label, intro, entries);
    const heading = entries.length ? { label, href: 'combined/' + name } : { label, note: 'No eligible files' };
    rows.push({ heading, cells: [metricCell(totals)] });
    return totals;
}

core.writeStyles(output + '/combined');
core.writeTreeScript(output + '/combined/tree.js');
const phpTotals = language('php', 'PHP lines', php, 'Each executable line reached during HTTP requests counts once.');
const jsTotals = language('js', 'JavaScript statements', javascript,
    'The overview counts statements. The directory groups them by starting line. Open a file to see statement, function and branch hits.');
const totals = language('template', 'Template lines', files, 'Twig or Latte expressions executed during HTTP requests.');
writeListing('index.html', 'Coverage by directory', '', listing);
core.writePage(output, 'index.html', {
    title: 'MarkoLens coverage report', style: 'combined/report.css', scripts: ['combined/tree.js'],
    body: core.render('overview', {
        sections: [{
            id: 'by-language', title: 'Coverage by language', open: true,
            content: core.render('table', {
                label: 'Coverage by language', headings: [{ label: 'Measurement', className: 'name' }, heading('Coverage')], rows
            })
        }, {
            id: 'by-directory', title: 'Coverage by directory', open: true, content: directory(listing, true)
        }],
        links: [{ label: 'Coverage summary (JSON)', href: 'coverage-summary.json' }]
    })
});

// Preserve the original template-only keys for existing consumers.
const summary = {
    totals, files, php: { totals: phpTotals, files: { ...php } },
    javascript: { totals: jsTotals, files: scripts }
};
writeFileSync(output + '/coverage-summary.json', JSON.stringify(summary, null, 2) + '\n');
