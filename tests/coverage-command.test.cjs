// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { hash } = require('node:crypto');

const compose = path.resolve(__dirname, '../compose');
const load = require('node:module').createRequire(path.join(compose, 'report/package.json'));
const { isCoverageId } = load('@magelens/core/browser-suite/v1/browser');
function fixture (t) {
    const cwd = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'marko-scope-')));
    t.after(() => fs.rmSync(cwd, { recursive: true, force: true }));
    const write = (file, content) => {
        fs.mkdirSync(path.dirname(path.join(cwd, file)), { recursive: true });
        fs.writeFileSync(path.join(cwd, file), content);
    };
    const read = load('@magelens/core/shared-coverage/v1/data').jsonReader(cwd);
    const run = (args, input, vendors = '') => spawnSync(process.execPath, args, {
        cwd, input, encoding: 'utf8',
        env: { ...process.env, MARKOLENS_VENDOR_ROOTS: vendors, NODE_PATH: path.join(compose, 'report/node_modules') }
    });
    return { cwd, write, read, run };
}

for (const runner of ['cypress', 'playwright']) {
    test(runner + ' probes the native demo without loading tests or matching excluded files', t => {
        const { run, read, write } = fixture(t);
        const suffix = runner === 'cypress' ? '.cy.js' : '.spec.ts';
        const script = fs.readFileSync(path.join(compose, 'demo/discover.cjs'));
        const select = () => run(['-', runner, 'selection.json'], script);
        write('cypress.config.cjs', "module.exports = {e2e: {specPattern: '**/*.cy.js', excludeSpecPattern: 'omit'}};");
        write('playwright.config.cjs', "module.exports = {testIgnore: '**/omit/**'};");
        write('omit/skip' + suffix, 'throw Error()');
        assert.equal(select().status, 3);
        write('nested/keep' + suffix, 'throw Error()');
        const result = select();
        assert.equal(result.status, 0, result.stderr);
        const {id, digest, ...selection} = read('selection.json');
        const specs = ['nested/keep' + suffix];
        const expected = { schema: 1, runner, specs };
        if (runner === 'playwright') {
            expected.rootDir = '.';
            expected.tags = [];
            expected.projects = [{name: '', testDir: '.', specs}];
        }
        assert.deepEqual(selection, expected);
        assert.match(digest, /^[0-9a-f]{64}$/);
        assert.ok(id);
    });
}

test('vendor settings, exclusions and required hits reach the exported JavaScript report', t => {
    const { cwd, write, read, run } = fixture(t);
    const prepare = vendors => run([path.join(compose, 'javascript/prepare.cjs')], undefined, vendors);
    const dir = 'storage/markolens/';
    fs.mkdirSync(path.join(cwd, dir), { recursive: true });
    const asset = 'public/cart.js';
    const source = 'window.cart = 1;';
    write(asset, source);
    write('public/ignore.js', 'window.ignore = 1;');
    write('vendor/shop/cart/Cart.php', '<?php');
    const config = { vendorRoots: ['vendor/shop/cart'], javascript: {
        libraries: [asset], requiredExecuted: [asset], exclude: [{ path: 'public/ignore.js', reason: 'fixture' }]
    } };
    const legacy = prepare('shop/cart');
    assert.equal(legacy.status, 0, legacy.stderr);
    const php = read(dir + 'application.json').php;
    assert.deepEqual(Object.keys(php), ['vendor/shop/cart/Cart.php']);
    write('coverage.config.json', JSON.stringify(config));
    assert.match(prepare('shop/cart').stderr, /Choose vendorRoots/);
    const prepared = prepare();
    assert.equal(prepared.status, 0, prepared.stderr);
    const inventory = read(dir + 'application.json');
    assert.deepEqual(inventory.php, php);
    assert.deepEqual(Object.keys(inventory.assets), [asset]);
    assert.equal(inventory.php['vendor/shop/cart/Cart.php'], hash('sha256', '<?php'));
    assert.equal(inventory.assets[asset].id, hash('sha256', asset));
    assert.equal(inventory.assets[asset].sha256, hash('sha256', source));
    assert.equal(inventory.baselineHash, hash('sha256', fs.readFileSync(path.join(cwd, dir + 'istanbul.json'))));
    assert.equal(inventory.scope.included[0].group, 'libraries');
    const data = { files: {}, php: {}, javascript: inventory.assets, sources: { [asset]: source },
        scope: { ...inventory.scope, run: inventory.baselineHash } };
    const render = counters => run([path.join(compose, 'report/render.cjs'), cwd],
        [data, read(dir + 'istanbul.json'), [asset, counters]].map(value => JSON.stringify(value) + '\n').join(''));
    assert.match(render([0]).stderr, /Required JavaScript asset did not execute/);
    const exported = render([1]);
    assert.equal(exported.status, 0, exported.stderr);
    assert.equal(read('coverage-summary.json').javascript.totals.covered, 1);
    write('coverage.config.json', JSON.stringify({ vendorRoots: ['vendor/no/package'] }));
    assert.match(prepare().stderr, /Missing vendor coverage root/);
});

test('JavaScript group reports separate library and application statements without duplicating source lines', t => {
    const { cwd, write, read, run } = fixture(t);
    const app = 'public/cart.js';
    const library = 'public/library.js';
    const sources = { [app]: 'window.cart = 1; window.saved = 2;', [library]: 'window.lib = 1;' };
    for (const [file, source] of Object.entries(sources)) write(file, source);
    fs.mkdirSync(path.join(cwd, 'storage/markolens'), { recursive: true });
    write('coverage.config.json', JSON.stringify({ javascript: { libraries: [library] } }));
    const prepared = run([path.join(compose, 'javascript/prepare.cjs')]);
    assert.equal(prepared.status, 0, prepared.stderr);
    const { assets, scope, baselineHash } = read('storage/markolens/application.json');
    const data = { files: {}, php: {}, javascript: assets, sources, scope: { ...scope, run: baselineHash } };
    const input = [data, read('storage/markolens/istanbul.json'), [app, [1, 0]]];
    const render = () => run([path.join(compose, 'report/render.cjs'), cwd],
        input.map(value => JSON.stringify(value) + '\n').join(''));
    const result = render();
    assert.equal(result.status, 0, result.stderr);
    const { javascript } = read('coverage-summary.json');
    assert.deepEqual(javascript.totals, { covered: 1, total: 3 });
    const { groups } = javascript;
    assert.equal(groups.all.statements.total, 3);
    assert.equal(groups.all.lines.total, 2);
    const html = name => fs.readFileSync(path.join(cwd, name), 'utf8');
    const { directoryData } = load('@magelens/core/shared-coverage/v1/data');
    const all = directoryData(html('combined/language-js.html')).files;
    assert.equal(all.length, 2);
    for (const [group, file, covered, total] of [['application', app, 1, 2], ['libraries', library, 0, 1]]) {
        assert.equal(javascript.files[file].group, group);
        assert.equal(groups[group].statements.covered, covered);
        assert.equal(groups[group].statements.total, total);
        assert.equal(groups[group].lines.total, 1);
        assert.equal(groups[group].lines.covered, covered);
        const href = 'combined/js-' + group + '.html';
        assert.ok(html('index.html').includes('href="' + href + '"'));
        const page = html(href);
        assert.ok(page.includes('>' + covered + ' / ' + total + '<'));
        assert.deepEqual(directoryData(page).files, all.filter(entry => entry.path === file));
    }
    data.scope.requiredExecuted = [library];
    const failed = render();
    assert.equal(failed.status, 1);
    assert.match(failed.stderr, /Required JavaScript asset did not execute: public\/library\.js/);
    assert.deepEqual(read('coverage-summary.json').javascript, javascript);
});

test('dotted package names and explicit vendor roots share validation before writing the inventory', t => {
    const { cwd, write, read, run } = fixture(t);
    const prepare = vendors => run([path.join(compose, 'javascript/prepare.cjs')], undefined, vendors);
    const inventory = 'storage/markolens/application.json';
    const configure = vendorRoots => write('coverage.config.json', JSON.stringify({ vendorRoots }));
    fs.mkdirSync(path.join(cwd, 'storage/markolens'), { recursive: true });
    write('public/cart.js', 'window.cart = 1;');
    write('vendor/shop.example/cart/Cart.php', '<?php');
    const result = prepare('shop.example/cart,shop.example/cart');
    assert.equal(result.status, 0, result.stderr);
    const php = read(inventory).php;
    assert.deepEqual(Object.keys(php), ['vendor/shop.example/cart/Cart.php']);
    configure(['vendor/shop.example/cart']);
    const explicit = prepare();
    assert.equal(explicit.status, 0, explicit.stderr);
    assert.deepEqual(read(inventory).php, php);
    const previous = read(inventory);
    function rejected (packages, message) {
        const failed = prepare(packages);
        assert.equal(failed.status, 1, failed.stderr);
        assert.match(failed.stderr, message);
        assert.deepEqual(read(inventory), previous);
    }
    configure([]);
    rejected('shop.example/cart', /Choose vendorRoots or MARKOLENS_VENDOR_ROOTS/);
    fs.unlinkSync(path.join(cwd, 'coverage.config.json'));
    for (const name of ['Shop/cart', 'shop/cart/src', 'shop/../cart', 'shop..example/cart', 'org/cart.', 'org/bad__name']) {
        rejected(name, /Invalid Composer package/);
    }
    rejected('shop.example/missing', /Missing vendor coverage root/);
    fs.symlinkSync('cart', path.join(cwd, 'vendor/shop.example/linked'));
    rejected('shop.example/linked', /Symlinked/);
    configure(['vendor/shop.example/linked']);
    rejected('', /Symlinked/);
    configure(['vendor/shop.example/cart', 'vendor/shop.example/cart/src']);
    rejected('', /overlapping/);
    configure(['vendor/shop.example/../cart']);
    rejected('', /Invalid/);
});

test('instrumented scripts publish independent observation IDs with a local crypto binding', t => {
    const { cwd, write, read, run } = fixture(t);
    const dir = 'storage/markolens/';
    fs.mkdirSync(path.join(cwd, dir), { recursive: true });
    const asset = 'public/customer.js';
    write(asset, 'const crypto = null; window.ready = true;');
    const result = run([path.join(compose, 'javascript/prepare.cjs')]);
    assert.equal(result.status, 0, result.stderr);
    const id = read(dir + 'application.json').assets[asset].id;
    const script = fs.readFileSync(path.join(cwd, dir, id + '.js'), 'utf8');
    const snapshots = [];
    function fetch (url, options) {
        snapshots.push(JSON.parse(options.body));
        return { ok: true };
    }
    for (let i = 0; i < 2; i++) {
        const page = { crypto, queueMicrotask, fetch };
        page.window = page;
        require('node:vm').runInNewContext(script, page);
        assert.equal(page.ready, true);
        assert.equal(snapshots[i].file, asset);
        assert.ok(isCoverageId(snapshots[i].id));
    }
    assert.notEqual(snapshots[0].id, snapshots[1].id);
});

test('the standalone installer and coverage entry points follow the shared command contract', () => {
    load('@magelens/core/coverage-command/v1/contract').checkAdapter(compose);
});
