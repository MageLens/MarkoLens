// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { createHash, randomBytes } = require('node:crypto');
const fs = require('node:fs');
const { createInstrumenter } = require('istanbul-lib-instrument');
const observe = require('./observe.cjs');

const dir = 'storage/markolens';
const token = randomBytes(24).toString('hex');
const digest = text => createHash('sha256').update(text).digest('hex');
const php = {};
const assets = {};
const scripts = {};

function visit (root, accept) {
    for (const entry of fs.readdirSync(root, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
        if (entry.name.startsWith('.') || /^(?:tests?|__tests__|node_modules|vendor|cypress|playwright)$/i.test(entry.name)) continue;
        const path = root + '/' + entry.name;
        if (entry.isDirectory()) visit(path, accept);
        else if (entry.isFile() && !/\.(?:test|spec|cy)\.m?js$/i.test(path)) accept(path);
    }
}

function scan (root, accept) {
    if (fs.realpathSync(root) !== process.cwd() + '/' + root) throw new Error('Invalid source directory ' + root);
    visit(root, accept);
}

function instrument (file) {
    if (!/\.m?js$/.test(file)) return;
    const source = fs.readFileSync(file, 'utf8');
    const tool = createInstrumenter({
        esModules: true, preserveComments: true, compact: false,
        coverageVariable: '__markolens__', coverageGlobalScope: 'globalThis', coverageGlobalScopeFunc: false
    });
    const code = tool.instrumentSync(source, file);
    const data = tool.lastFileCoverage();
    if (!data || data.path !== file) throw new Error('Cannot instrument ' + file);
    const id = digest(file);
    const count = Object.keys(data.s).length + Object.keys(data.f).length + Object.values(data.b).flat().length;
    assets[file] = { id, count, sha256: digest(source) };
    scripts[file] = data;
    const observer = '(' + observe + ')(' + [file, token].map(value => JSON.stringify(value)).join(',') + ');';
    // Keep directives, including "use strict", at the beginning of each program.
    fs.writeFileSync(dir + '/' + id + '.js', code + '\n;' + observer + '\n');
}

const roots = ['app', 'modules'].filter(root => fs.existsSync(root));
for (const name of (process.env.MARKOLENS_VENDOR_ROOTS || '').split(',').filter(Boolean)) {
    if (!/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/.test(name)) throw new Error('Invalid vendor package ' + name);
    roots.push('vendor/' + name);
}
for (const root of roots) scan(root, file => {
    if (file.endsWith('.php')) php[file] = digest(fs.readFileSync(file));
});
scan('public', instrument);
const baseline = JSON.stringify(scripts);
fs.writeFileSync(dir + '/application.json', JSON.stringify({ token, php, assets, baselineHash: digest(baseline) }));
fs.writeFileSync(dir + '/istanbul.json', baseline);
fs.writeFileSync(dir + '/snapshots.jsonl', '');
