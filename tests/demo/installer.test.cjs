// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const assert = require('node:assert/strict');
const { test } = require('node:test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

function project (t) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'markolens-install-'));
    t.after(() => fs.rmSync(root, { force: true, recursive: true }));
    const compose = path.resolve(__dirname, '../../compose');
    for (const entry of ['install.sh', 'demo', 'bin']) {
        fs.cpSync(path.join(compose, entry), path.join(root, entry), { recursive: true });
    }
    const log = path.join(root, 'commands');
    for (const command of ['git', 'docker']) {
        fs.writeFileSync(path.join(root, command), '#!/bin/sh\necho "' + command + ' $*" >> "$LOG"\n', { mode: 0o755 });
    }
    return {
        root,
        commands: () => fs.existsSync(log) ? fs.readFileSync(log, 'utf8') : '',
        run: (args, executable = './install.sh') => spawnSync(executable, args, {
            cwd: root, encoding: 'utf8',
            env: { PATH: root + ':' + process.env.PATH, LOG: log, MARKO_APP: '/project' }
        })
    };
}

test('the demo and report lock Istanbul to the same tagged Core archive', () => {
    const manifest = require('../../compose/report/package.json');
    const { packages } = require('../../compose/report/package-lock.json');
    const core = packages['node_modules/@magelens/core'];
    assert.equal(core.resolved, manifest.dependencies['@magelens/core']);
    assert.equal(core.resolved, 'https://codeload.github.com/MageLens/Core/tar.gz/refs/tags/v' + core.version);
    assert.match(core.integrity, /^sha512-/);
    assert.equal(manifest.dependencies['istanbul-lib-coverage'], core.peerDependencies['istanbul-lib-coverage']);
    assert.equal(packages['node_modules/istanbul-lib-coverage'].version, core.peerDependencies['istanbul-lib-coverage']);
});

test('host tests and demo select their runners through the same Core archive', () => {
    const demo = require('../../compose/report/package-lock.json').packages;
    const host = require('../../package-lock.json').packages;
    const core = demo['node_modules/@magelens/core'];
    assert.equal(host['node_modules/cypress'], undefined);
    for (const [packages, manifest] of [[host, require('../../package.json')], [demo, require('../../compose/report/package.json')]]) {
        const selected = packages === host ? ['@playwright/test'] : ['@playwright/test', 'cypress'];
        for (const name of selected) {
            assert.equal(manifest.devDependencies[name], '*');
            assert.equal(packages[''].devDependencies[name], '*');
            assert.equal(packages['node_modules/' + name].version, core.peerDependencies[name]);
        }
        for (const name of ['playwright', 'playwright-core']) {
            assert.equal(manifest.devDependencies[name], undefined);
            assert.equal(packages['node_modules/' + name].version, core.peerDependencies['@playwright/test']);
        }
    }
    assert.equal(host['node_modules/@magelens/core'].integrity, core.integrity);
    assert.equal(require('../../package.json').devDependencies['@magelens/core'], core.resolved);
    assert.equal(host['node_modules/@magelens/core'].resolved, core.resolved);
});

test('ordinary installation never downloads samples or builds a browser', t => {
    const p = project(t);
    const result = p.run([]);
    assert.equal(result.status, 0, result.stderr);
    assert.match(p.commands(), /docker compose build web report\n/);
    assert.doesNotMatch(p.commands(), /git|runner|sample/i);
});

test('reject ambiguous choices and non-demo flags before any downloads', t => {
    const p = project(t);
    for (const args of [['--demo', '--latte', '--twig'], ['--demo', '--playwright', '--cypress'],
        ['--latte'], ['--playwright'], ['--unknown']]) {
        assert.equal(p.run(args).status, 2);
    }
    assert.equal(p.commands(), '');
});

test('missing profiles, invalid pins and stale profiles stop before starting Docker', t => {
    const p = project(t);
    assert.equal(p.run([], './bin/run-coverage').status, 1);
    fs.mkdirSync(path.join(p.root, '.runtime'));
    fs.writeFileSync(path.join(p.root, '.runtime/install-profile'), 'twig cypress ' + '0'.repeat(40) + '\n');
    assert.equal(p.run([], './bin/run-coverage').status, 1);
    fs.writeFileSync(path.join(p.root, 'demo/samples.commit'), 'main\n');
    assert.equal(p.run(['--demo']).status, 1);
    assert.equal(p.commands(), '');
});

test('reinstall preserves changes to the downloaded suite and the previous selection', t => {
    const p = project(t);
    const pin = fs.readFileSync(path.join(p.root, 'demo/samples.commit'), 'utf8').trim();
    const suite = path.join(p.root, '.runtime', pin, 'Test/Cypress');
    fs.mkdirSync(suite, { recursive: true });
    const spec = path.join(suite, 'admin-panel.cy.js');
    const profile = path.join(p.root, '.runtime/install-profile');
    fs.writeFileSync(spec, 'local change');
    fs.writeFileSync(profile, 'latte playwright ' + pin + '\n');

    // Simulate the pinned tree without contacting GitHub or starting a browser.
    fs.writeFileSync(path.join(p.root, 'git'), `#!/bin/sh
case "$3" in
    rev-parse) echo ${pin} ;;
    archive)
        mkdir -p Test/Cypress/fixtures/example
        touch Test/Cypress/fixtures/example/composer.json Test/Cypress/package-lock.json
        echo published > Test/Cypress/admin-panel.cy.js
        tar -cf - Test ;;
esac
`);
    const result = p.run(['--demo']);
    assert.equal(result.status, 1);
    assert.match(result.stderr, /Move your edited/);
    assert.equal(fs.readFileSync(spec, 'utf8'), 'local change');
    assert.equal(fs.readFileSync(profile, 'utf8'), 'latte playwright ' + pin + '\n');
    assert.equal(p.commands(), '');
});
