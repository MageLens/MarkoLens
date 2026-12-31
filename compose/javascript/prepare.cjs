// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { randomBytes } = require('node:crypto');
const fs = require('node:fs');
const { template, transformSync, types } = require('@babel/core');
const { defaultOpts, programVisitor } = require('istanbul-lib-instrument');
const { readConfig, vendorRoots } = require('@magelens/core/coverage-command/v1');
const { newCoverageId } = require('@magelens/core/browser-suite/v1/browser');
const { createScope, digest } = require('@magelens/core/istanbul-coverage/v1');
const { capture, observe } = require('./observe.cjs');

const dir = 'storage/markolens';
const token = randomBytes(24).toString('hex');
const php = {};
const assets = {};
const scripts = {};

const captureTransport = template.statement(`
    (globalThis.__markolens__ ??= {}).transport ??= (${capture})(globalThis, %%hoisted%%);
`);

const excluded = require('@magelens/core/coverage-command/v1/config').sourceExclusion({
    directories: ['test', 'tests', '__tests__', 'node_modules', 'vendor'],
    script: /\.m?js$/, testSuffix: true, supportTrees: true
});

function visit (root, accept) {
    for (const entry of fs.readdirSync(root, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
        const name = entry.name.toLowerCase();
        if (name.startsWith('.') || excluded(name + '/')) continue;
        const path = root + '/' + entry.name;
        if (entry.isDirectory()) visit(path, accept);
        else if (entry.isFile() && !excluded(name)) accept(path);
    }
}

function scan (root, accept) {
    if (fs.realpathSync(root) !== process.cwd() + '/' + root) throw new Error('Invalid source directory ' + root);
    visit(root, accept);
}

function instrument (file) {
    const source = fs.readFileSync(file, 'utf8');
    const visitor = programVisitor(types, file, {
        coverageVariable: '__markolens__', coverageGlobalScope: 'globalThis', coverageGlobalScopeFunc: false
    });
    let data;
    const program = {
        enter: visitor.enter,
        exit (path) {
            data = visitor.exit(path)?.fileCoverage;
            // Insert after directives such as "use strict", outside Istanbul's probes.
            const hoisted = path.node.sourceType === 'script' && path.node.body.some(
                node => types.isFunctionDeclaration(node) && node.id.name === 'fetch'
            );
            path.node.body.unshift(captureTransport({ hoisted: types.booleanLiteral(hoisted) }));
        }
    };
    const { code } = transformSync(source, {
        filename: file, configFile: false, babelrc: false, compact: false,
        sourceType: file.endsWith('.mjs') ? 'module' : 'unambiguous',
        parserOpts: { plugins: defaultOpts.parserPlugins },
        plugins: [{ visitor: { Program: program } }]
    });
    if (!data || data.path !== file) throw new Error('Cannot instrument ' + file);
    const id = digest(file);
    const count = Object.keys(data.s).length + Object.keys(data.f).length + Object.values(data.b).flat().length;
    assets[file] = { id, count, sha256: digest(source) };
    scripts[file] = data;
    const observer = '(' + observe + ')(' + [JSON.stringify(file), JSON.stringify(token), newCoverageId].join(',') + ');';
    fs.writeFileSync(dir + '/' + id + '.js', code + '\n;' + observer + '\n');
}

const roots = ['app', 'modules'].filter(root => fs.existsSync(root));
const config = readConfig();
const packages = (process.env.MARKOLENS_VENDOR_ROOTS || '').split(',').filter(Boolean);
if (packages.length) {
    if (packages.some(name => !/^[a-z0-9][a-z0-9_.-]*\/[a-z0-9][a-z0-9_.-]*$/.test(name))) {
        throw new Error('Expected comma-separated Composer package names in MARKOLENS_VENDOR_ROOTS.');
    }
    if (config.vendorRoots !== undefined) throw new Error('Choose vendorRoots or MARKOLENS_VENDOR_ROOTS.');
    config.vendorRoots = [...new Set(packages)].map(name => 'vendor/' + name);
}
const vendors = vendorRoots('.', config, {required: true});
roots.push(...vendors);
for (const root of roots) scan(root, file => {
    if (file.endsWith('.php')) php[file] = digest(fs.readFileSync(file));
});
const files = [];
scan('public', file => { if (/\.m?js$/.test(file)) files.push(file); });
const scope = createScope(files, config.javascript ?? {}, { sourceRoot: '/app' });
for (const entry of scope.included) instrument(entry.path);
const baseline = JSON.stringify(scripts);
fs.writeFileSync(dir + '/application.json', JSON.stringify({ token, php, assets, scope, baselineHash: digest(baseline) }));
fs.writeFileSync(dir + '/istanbul.json', baseline);
fs.writeFileSync(dir + '/snapshots.jsonl', '');
