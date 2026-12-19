// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { readFileSync, writeFileSync } = require('node:fs');
const core = require('@magelens/core/shared-coverage/v1');
const { scopedFile } = require('./magelens/combined-report/data.cjs');
const { directoryView, writeTree } = require('./magelens/combined-report/index.cjs');

const output = process.argv[2] ?? '/output';
const { files, sources } = JSON.parse(readFileSync(0, 'utf8'));
const templates = Object.entries(files).map(([path, file]) => {
    const lines = new Map(Object.entries(file.lines).map(([number, hits]) => [Number(number), { hits }]));
    // Core's HTML template badge is independent of the application's filename suffix.
    return scopedFile({ path, extension: 'html', warnings: [] }, { template: { lines } });
});

core.writeStyles(output + '/combined');
core.writeTreeScript(output + '/combined/tree.js');
const tree = writeTree(templates, path => sources[path], {
    directory: output, target: 'combined/index.html', mode: 'directory', title: 'Template coverage by directory',
});
core.writePage(output, 'index.html', {
    title: 'MarkoLens coverage report',
    style: 'combined/report.css',
    scripts: ['combined/tree.js'],
    body: core.render('overview', {
        intro: 'Server-side template lines executed during HTTP requests.',
        sections: [{
            id: 'by-directory', title: 'Coverage by directory', open: true,
            content: directoryView(tree.directories, tree.files, { embedded: true }),
        }],
        links: [{ label: 'Coverage summary (JSON)', href: 'coverage-summary.json' }],
    }),
});

const { covered, total } = tree.directories.get('');
const summary = { totals: { covered, total }, files };
writeFileSync(output + '/coverage-summary.json', JSON.stringify(summary, null, 2) + '\n');
