// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { readFileSync, writeFileSync } = require('node:fs');
const core = require('@magelens/core/shared-coverage/v1');
const { scopedFile } = require('./magelens/combined-report/data.cjs');
const { writeTree } = require('./magelens/combined-report/index.cjs');

const output = process.argv[2] ?? '/output';
const { files, php, javascript, sources } = JSON.parse(readFileSync(0, 'utf8'));
const source = path => sources[path];

function lineFiles (scope, type, extension) {
    return Object.entries(scope).map(([path, file]) => {
        const lines = new Map(Object.entries(file.lines).map(([number, hits]) => [Number(number), { hits }]));
        return scopedFile({ path, extension, warnings: [] }, { [type]: { lines } });
    });
}

const scripts = Object.entries(javascript).map(([path, file]) => {
    const js = core.adapters.javascript(file.data);
    if (js.unmapped) throw new Error('JavaScript statements lack source locations in ' + path);
    return scopedFile({ path, extension: 'js', warnings: [] }, { js });
});
const templateFiles = lineFiles(files, 'template', 'html');
const phpFiles = lineFiles(php, 'php', 'php');

core.writeStyles(output + '/combined');
core.writeTreeScript(output + '/combined/tree.js');
const rows = [];
function language (key, label, entries, note) {
    const href = 'combined/language-' + key + '.html';
    let metric = { covered: 0, total: 0 };
    if (entries.length) {
        const view = writeTree(entries, source, { directory: output, target: href, title: label, mode: 'language', intro: note });
        const { covered, total } = view.directories.get('');
        metric = { covered, total };
        if (key === 'js') metric = core.adapters.countUnits(entries.flatMap(file => Object.values(javascript[file.path].data.s)));
    }
    const heading = entries.length ? { label, href } : { label, note: 'No eligible files' };
    rows.push({ heading, cells: [{ metric: core.metric(metric.covered, metric.total) }] });
    return metric;
}

const phpTotals = language('php', 'PHP lines', phpFiles, 'Each executable line reached during HTTP requests counts once.');
const jsTotals = language('js', 'JavaScript statements', scripts,
    'The overview counts statements. The directory groups them by starting line. Open a file to see statement, function and branch hits.');
const totals = language('template', 'Template lines', templateFiles, 'Twig or Latte expressions executed during HTTP requests.');
const tree = writeTree([...templateFiles, ...phpFiles, ...scripts], source, {
    directory: output, target: 'combined/index.html', mode: 'directory', title: 'Coverage by directory'
});
core.writePage(output, 'index.html', {
    title: 'MarkoLens coverage report',
    style: 'combined/report.css',
    scripts: ['combined/tree.js'],
    body: core.render('overview', {
        sections: [{
            id: 'by-language', title: 'Coverage by language', open: true,
            content: core.render('table', {
                label: 'Coverage by language', headings: [{ label: 'Measurement', className: 'name' }, { label: 'Coverage', span: 3 }], rows
            })
        }, {
            id: 'by-directory', title: 'Coverage by directory', open: true,
            content: core.renderDirectory({
                embedded: true, directories: [...tree.directories.values()],
                files: tree.files.map(file => ({ ...file, href: 'combined/' + file.href })),
                guide: ['PHP counts executable lines. JavaScript statements and template expressions count on their starting lines.',
                    'Each source line counts once. Directory totals include every file below the directory.']
            })
        }],
        links: [{ label: 'Coverage summary (JSON)', href: 'coverage-summary.json' }]
    })
});

// Preserve the original template-only keys for existing consumers.
const summary = {
    totals, files, php: { totals: phpTotals, files: { ...php } },
    javascript: {
        totals: jsTotals,
        files: Object.fromEntries(scripts.map(({ path, dimensions: { js } }) => [path, {
            sha256: javascript[path].sha256,
            lines: Object.fromEntries([...js.lines].map(([line, entry]) => [line, entry.hits])),
            metrics: js.metrics, counters: js.counters
        }]))
    }
};
writeFileSync(output + '/coverage-summary.json', JSON.stringify(summary, null, 2) + '\n');
