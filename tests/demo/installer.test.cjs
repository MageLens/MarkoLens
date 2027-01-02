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
    const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'markolens-install-')));
    t.after(() => fs.rmSync(root, { force: true, recursive: true }));
    const compose = path.resolve(__dirname, '../../compose');
    const load = require('node:module').createRequire(path.join(compose, 'report/package.json'));
    const { copyFixtureFiles } = load('@magelens/core/coverage-command/v1/contract');
    copyFixtureFiles(compose, root, ['install.sh', 'demo', 'bin', 'report/package.json', 'report/package-lock.json']);
    const app = path.join(root, 'test project');
    for (const dir of ['public', 'storage', 'vendor']) fs.mkdirSync(path.join(app, dir), { recursive: true });
    fs.writeFileSync(path.join(app, 'vendor/autoload.php'), '');
    const log = path.join(root, 'commands');
    const pin = fs.readFileSync(path.join(root, 'demo/samples.commit'), 'utf8').trim();
    // Exercise the real installers, Core ownership check and report export with stubbed services.
    fs.writeFileSync(path.join(root, 'git'), `#!/bin/bash
set -eu
echo "git $*" >> "$LOG"
case "$3" in
    rev-parse) echo ${pin} ;;
    archive)
        mkdir -p "$5"/fixtures/{example,public}
        touch "$5"/{fixtures/example/composer.json,fixtures/public/drafts.js,package-lock.json}
        tar -cf - "$5" ;;
esac
`, { mode: 0o755 });
    fs.writeFileSync(path.join(root, 'docker'), `#!/bin/bash
set -eu
if [[ $1 == info ]]; then exit 0; fi
if [[ $* == 'compose version --short' ]]; then echo 2.24.4; exit 0; fi
if [[ $1 == ps ]]; then
    [[ $2 == -a && $* == *'label=com.docker.compose.config-hash'* ]]
    [[ $* == *"label=com.docker.compose.project=$COMPOSE_PROJECT_NAME "* ]]
    if [[ \${FAIL_AT:-} == ps ]]; then exit 1; fi
    if [[ -n \${OWNER:-} ]]; then printf 'web\\t%s\\n' "$OWNER"; fi
    exit 0
fi
echo "$MARKO_APP | docker $*" >> "$LOG"
if [[ -n \${FAIL_AT:-} && $* == *"$FAIL_AT"* ]]; then exit 1; fi
case "$*" in
    'compose build web report')
        if [[ -n \${SWITCH_LINK:-} ]]; then
            unlink "$SWITCH_LINK"
            ln -s "$NEXT_APP" "$SWITCH_LINK"
        fi ;;
    *discovery.yaml*)
        [[ -d "$MARKO_APP/storage" && -d "$MARKO_APP/database" ]] || exit 81
        [[ ! -e "$MARKO_APP/app" && ! -e "$MARKO_APP/config" && ! -e "$MARKO_APP/composer.json" ]] || exit 82
        if [[ -n \${NODE_PATH:-} ]]; then
            cd "$MARKO_SUITE"
            exec node - "$MARKO_RUNNER" "$MARKO_APP/database/selection.json"
        fi ;;
    *'config --environment') echo "COMPOSE_PROJECT_NAME=\${COMPOSE_PROJECT_NAME:-default-project}" ;;
    'compose port web 8080') echo 127.0.0.1:8123 ;;
    *'exec -T web php /opt/markolens/report.php') echo "export from $COMPOSE_PROJECT_NAME" >> "$LOG" ;;
    'run '*)
        mkdir -p "$MARKO_APP"/vendor/marko/admin-panel{,-twig,-latte}
        touch "$MARKO_APP"/vendor/marko/admin-panel{,-twig,-latte}/LICENSE
        ;;
    *regressions/run.cjs*) touch "$MARKO_APP/database/cypress-runner-results.json" ;;
    *':/output report')
        output="$*"
        output=\${output%:/output report}
        output=\${output##*--volume }
        mkdir "$output/combined"
        touch "$output"/{index.html,coverage-summary.json,combined/tree.js} ;;
esac
`, { mode: 0o755 });
    return {
        root, app, pin,
        profile: path.join(root, '.runtime/install-profile'),
        clear: () => fs.writeFileSync(log, ''),
        commands: () => fs.existsSync(log) ? fs.readFileSync(log, 'utf8') : '',
        run: (args, executable = './install.sh', env = {}) => spawnSync(executable, args, {
            cwd: root, encoding: 'utf8',
            env: { PATH: root + ':' + process.env.PATH, HOME: os.homedir(), XDG_CACHE_HOME: process.env.XDG_CACHE_HOME,
                LOG: log, MARKO_APP: app, ...env }
        })
    };
}

test('the demo and report lock Istanbul to the same immutable Core archive', () => {
    const manifest = require('../../compose/report/package.json');
    const { packages } = require('../../compose/report/package-lock.json');
    const core = packages['node_modules/@magelens/core'];
    assert.equal(core.resolved, manifest.dependencies['@magelens/core']);
    const checkout = fs.readFileSync(path.resolve(__dirname, '../../compose/bin/checkout.sh'), 'utf8');
    assert.equal(core.version, checkout.match(/^core_version=(\d+\.\d+\.\d+)$/m)[1]);
    assert.equal(core.resolved, 'https://codeload.github.com/MageLens/Core/tar.gz/refs/tags/v' + core.version);
    const digest = checkout.match(/^core_sha512=([a-f0-9]{128})$/m)[1];
    assert.equal(core.integrity, 'sha512-' + Buffer.from(digest, 'hex').toString('base64'));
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
    const checkout = fs.readFileSync(path.resolve(__dirname, '../../compose/bin/checkout.sh'), 'utf8');
    assert.equal(checkout.match(/^core_version=(.+)$/m)[1], core.version);
    const digest = Buffer.from(checkout.match(/^core_sha512=(.+)$/m)[1], 'hex');
    assert.equal('sha512-' + digest.toString('base64'), core.integrity);
});

test('ordinary installation never downloads samples or builds a browser', t => {
    const p = project(t);
    const result = p.run([]);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(p.commands(), ['config --environment', 'build web report', 'up -d --force-recreate --wait web', 'port web 8080']
        .map(command => p.app + ' | docker compose ' + command + '\n').join(''));
    assert.match(result.stdout, /COMPOSE_PROJECT_NAME=default-project \.\/bin\/report/);
});

test('a symlink switch during the build cannot change the application served or advertised', t => {
    const p = project(t);
    const link = path.join(p.root, 'current');
    const next = path.join(p.root, 'next');
    fs.cpSync(p.app, next, { recursive: true });
    fs.symlinkSync(p.app, link);
    const installed = p.run([], './install.sh', { MARKO_APP: link, SWITCH_LINK: link, NEXT_APP: next });
    assert.equal(installed.status, 0, installed.stderr);
    const target = fs.realpathSync(p.app);
    assert.equal(fs.realpathSync(link), fs.realpathSync(next));
    assert.ok(p.commands().includes(target + ' | docker compose up -d --force-recreate --wait web'));
    assert.ok(!p.commands().includes(link));
    assert.ok(fs.readFileSync(p.profile, 'utf8').endsWith('\n' + target + '\n'));
    assert.ok(installed.stdout.includes('Run your tests for ' + target + ' against'));
    assert.ok(!installed.stdout.includes(link));
    p.clear();
    const conflict = p.run([], './bin/report', { MARKO_APP: link });
    assert.equal(conflict.status, 1);
    assert.match(conflict.stderr, /MARKO_APP differs/);
    assert.equal(p.commands(), '');
    assert.equal(p.run([], './bin/report', { MARKO_APP: undefined }).status, 0);
    assert.ok(p.commands().includes(target + ' | docker compose '));
});

test('reject ambiguous choices and non-demo flags before any downloads', t => {
    const p = project(t);
    for (const args of [['--demo', '--latte', '--twig'], ['--demo', '--playwright', '--cypress'],
        ['--latte'], ['--playwright'], ['--unknown']]) {
        assert.equal(p.run(args).status, args.length === 1 && ['--latte', '--playwright'].includes(args[0]) ? 2 : 1);
    }
    assert.equal(p.commands(), '');
});

test('reinstall preserves changes to the downloaded suite and the previous selection', t => {
    const p = project(t);
    const { pin, profile } = p;
    const suite = path.join(p.root, '.runtime', pin, 'Test/Cypress');
    fs.mkdirSync(suite, { recursive: true });
    const spec = path.join(suite, 'admin-panel.cy.js');
    fs.writeFileSync(spec, 'local change');
    fs.writeFileSync(profile, 'v1 demo latte playwright ' + pin + '\n');

    const result = p.run(['--demo']);
    assert.equal(result.status, 1);
    assert.match(result.stderr, /Move your edited/);
    assert.equal(fs.readFileSync(spec, 'utf8'), 'local change');
    assert.equal(fs.readFileSync(profile, 'utf8'), 'v1 demo latte playwright ' + pin + '\n');
    assert.doesNotMatch(p.commands(), /docker/);
});

const coverage = './bin/run-coverage';

test('a busy checkout rejects competing installers, coverage and exports before any external commands', t => {
    const p = project(t);
    assert.equal(p.run([]).status, 0);
    const before = fs.readFileSync(p.profile, 'utf8');
    const lock = path.join(p.root, '.runtime/workflow.lock');
    fs.mkdirSync(lock);
    p.clear();
    for (const [command, args] of [['./install.sh', []], ['./install.sh', ['--demo']], [coverage, []], ['./bin/report', []]]) {
        const result = p.run(args, command, { COMPOSE_PROJECT_NAME: 'another-project' });
        assert.equal(result.status, 1, command);
        assert.match(result.stderr, /workflow\.lock.*active install/);
        assert.ok(fs.statSync(lock).isDirectory());
    }
    assert.equal(p.run(['--help'], coverage).status, 0);
    assert.equal(p.run(['--help']).status, 0);
    assert.equal(p.commands(), '');
    assert.equal(fs.readFileSync(p.profile, 'utf8'), before);
    assert.equal(fs.existsSync(path.join(p.root, 'coverage')), false);
    fs.rmdirSync(lock);
});

test('failed export releases the workflow lock and preserves the previous report', t => {
    const p = project(t);
    assert.equal(p.run([]).status, 0);
    const output = path.join(p.root, 'coverage');
    fs.mkdirSync(output);
    fs.writeFileSync(path.join(output, 'index.html'), 'previous report');
    const result = p.run([], './bin/report', { FAIL_AT: ':/output report' });
    assert.equal(result.status, 1);
    assert.deepEqual(fs.readdirSync(output), ['index.html']);
    assert.equal(fs.readFileSync(path.join(output, 'index.html'), 'utf8'), 'previous report');
    assert.equal(p.run([], './bin/report').status, 0);
    assert.equal(fs.existsSync(path.join(p.root, '.runtime/workflow.lock')), false);
});

test('another checkout cannot install, advertise or export the same Compose project', t => {
    const p = project(t);
    const env = { OWNER: path.join(p.root, 'other checkout'), COMPOSE_PROJECT_NAME: 'shared' };
    const output = path.join(p.root, 'coverage');
    fs.mkdirSync(output);
    fs.writeFileSync(path.join(output, 'index.html'), 'previous report');
    const manual = p.run([], './bin/report', env);
    assert.equal(manual.status, 1);
    assert.match(manual.stderr, /another checkout/);
    assert.doesNotMatch(p.commands(), /build|up |exec |run /);

    const alias = path.join(p.root, 'alias');
    fs.symlinkSync(p.root, alias);
    assert.equal(p.run([], './install.sh', { ...env, OWNER: alias }).status, 0);
    const saved = fs.readFileSync(p.profile, 'utf8');
    p.clear();
    for (const command of ['./install.sh', coverage, './bin/report']) {
        const result = p.run([], command, env);
        assert.equal(result.status, 1);
        assert.match(result.stderr, /another checkout/);
        assert.doesNotMatch(result.stderr, /http:|bin\/report/);
    }
    assert.equal(fs.readFileSync(p.profile, 'utf8'), saved);
    assert.equal(fs.readFileSync(path.join(output, 'index.html'), 'utf8'), 'previous report');
    assert.doesNotMatch(p.commands(), /build|up |exec |run /);
    assert.match(p.run([], coverage, { OWNER: alias }).stderr, /No managed suite/);
});

test('a corrupt Core archive or failed container lookup stops before changes', t => {
    const p = project(t);
    const cache = path.join(p.root, 'magelens/core');
    const core = require('../../compose/report/package-lock.json').packages['node_modules/@magelens/core'];
    const digest = Buffer.from(core.integrity.slice('sha512-'.length), 'base64').toString('hex');
    fs.mkdirSync(cache, { recursive: true });
    fs.writeFileSync(path.join(cache, digest + '.tar.gz'), 'invalid');
    const corrupt = p.run([], './install.sh', { XDG_CACHE_HOME: p.root });
    assert.equal(corrupt.status, 1);
    assert.match(corrupt.stderr, /checksum mismatch/);
    assert.equal(p.run([], './install.sh', { FAIL_AT: 'ps' }).status, 1);
    assert.doesNotMatch(p.commands(), /build|up |exec |run /);
    assert.equal(fs.existsSync(p.profile), false);
});

test('coverage handles help and unsupported options before looking up an installation', t => {
    const p = project(t);
    for (const flag of ['--help', '-h']) {
        const result = p.run([flag], coverage);
        assert.equal(result.status, 0);
        assert.match(result.stdout, /--runner=cypress\|playwright/);
        assert.match(result.stdout, /\.\/bin\/report/);
    }
    for (const args of [['--start'], ['--unknown'], ['--runner=other'], ['--runner=cypress', '--runner=playwright']]) {
        const result = p.run(args, coverage);
        assert.equal(result.status, 1);
        assert.match(result.stderr, /--help/);
    }
    for (const args of [[], ['--runner=cypress']]) {
        const missing = p.run(args, coverage);
        assert.equal(missing.status, 1);
        assert.match(missing.stderr, /MARKO_APP.*install\.sh --demo/);
    }
    assert.equal(fs.existsSync(path.join(p.root, '.runtime')), false);
    assert.equal(p.commands(), '');
});

test('reject invalid targets, legacy or malformed selections and stale pins before Docker', t => {
    const p = project(t);
    for (const target of ['test project', p.root, p.app + '/missing']) {
        const result = p.run([], './install.sh', { MARKO_APP: target });
        assert.equal(result.status, 1);
        assert.match(result.stderr, /MARKO_APP/);
    }
    fs.mkdirSync(path.join(p.root, '.runtime'));
    const demo = 'twig cypress ' + p.pin;
    for (const record of ['', demo, 'v1 demo ' + demo + ' extra', 'v1 demo ' + demo + '\nv1 app',
        'v1 demo latte unknown ' + p.pin, 'v1 demo unknown cypress ' + p.pin, 'v1 demo twig cypress ' + '0'.repeat(40),
        'v1 app 127.0.0.1:8123 ' + p.app, 'v1 app ../invalid 127.0.0.1:8123 ' + p.app,
        'v1 app server 127.0.0.1:8123 relative', 'v1 app server 127.0.0.1:8123 /missing', 'v1 app server 127.0.0.1:99999 ' + p.app,
        'v1 demo ' + demo]) {
        fs.writeFileSync(p.profile, record + '\n');
        const result = p.run([], coverage);
        assert.equal(result.status, 1, record);
        assert.match(result.stderr, /install\.sh/);
    }
    fs.writeFileSync(path.join(p.root, 'demo/samples.commit'), 'main\n');
    assert.equal(p.run(['--demo']).status, 1);
    assert.equal(p.commands(), '');
});

test('demo → application selects the external server and leaves reports untouched', t => {
    const p = project(t);
    const demo = p.run(['--demo']);
    assert.equal(demo.status, 0, demo.stderr);
    const report = path.join(p.root, 'coverage/index.html');
    fs.writeFileSync(report, 'previous report');
    p.clear();
    const install = p.run([]);
    assert.equal(install.status, 0, install.stderr);
    assert.ok(install.stdout.includes(p.app));
    assert.doesNotMatch(p.commands(), /^git |docker .*runner|demo\/compose\.yaml/m);
    p.clear();
    for (const [args, env] of [[[], {}], [[], { MARKO_APP: undefined }], [['--runner=cypress'], {}]]) {
        const result = p.run(args, coverage, env);
        assert.equal(result.status, 1);
        assert.ok(result.stderr.includes(p.app));
        assert.match(result.stderr, /No managed suite.*http:\/\/127\.0\.0\.1:8123/);
        assert.match(result.stderr, /cumulative coverage with MARKO_APP=.*\.\/bin\/report/);
    }
    assert.match(p.run([], coverage, { MARKO_APP: p.root }).stderr, /differs.*install\.sh/);
    assert.equal(p.commands(), '');
    assert.equal(fs.readFileSync(report, 'utf8'), 'previous report');
});

for (const [driver, runner, other] of [['twig', 'cypress', 'playwright'], ['latte', 'playwright', 'cypress']]) {
    test('application → explicit demo installs and reruns ' + runner, t => {
        const p = project(t);
        assert.equal(p.run([]).status, 0);
        const install = p.run(['--demo', '--' + runner, '--' + driver]);
        assert.equal(install.status, 0, install.stderr);
        assert.equal(fs.readFileSync(p.profile, 'utf8'), `v2 demo ${driver} ${p.pin}\n1 demo ${runner} managed\n${fs.realpathSync(p.root)}\n`);
        p.clear();
        const mismatch = p.run(['--runner=' + other], coverage);
        assert.equal(mismatch.status, 1);
        assert.match(mismatch.stderr, /not installed.*install\.sh --demo/);
        assert.match(p.run([p.profile], coverage).stderr, /Unknown option.*--help/);
        assert.equal(p.commands(), '');
        for (const [args, env] of [[[], { MARKO_APP: undefined }], [['--runner=' + runner], {}]]) {
            p.clear();
            const result = p.run(args, coverage, env);
            assert.equal(result.status, 0, result.stderr);
            assert.match(result.stdout, new RegExp('Running ' + runner + ' on Marko Admin Panel', 'i'));
            if (args.length) assert.match(result.stdout, /ignores MARKO_APP/);
            assert.match(p.commands(), /\.runtime\/coverage\.[^/]+\/app \| docker .*runner node - .*selection\.json$/m);
            assert.ok(!p.commands().includes(p.app));
            assert.doesNotMatch(p.commands(), /git /);
        }
    });
}

test('native demo discovery rejects empty and linked suites before application or report changes', t => {
    const p = project(t);
    const env = { NODE_PATH: path.resolve(__dirname, '../../compose/report/node_modules') };
    for (const runner of ['cypress', 'playwright']) {
        assert.equal(p.run(['--demo', '--' + runner]).status, 0);
        const report = path.join(p.root, 'coverage/index.html');
        fs.writeFileSync(report, 'previous report');
        const suite = path.join(p.root, '.runtime', p.pin, 'Test', runner === 'playwright' ? 'Playwright' : 'Cypress');
        fs.writeFileSync(path.join(suite, runner + '.config.cjs'), 'module.exports = {e2e: {}};');
        function refused (status) {
            p.clear();
            const result = p.run([], coverage, env);
            assert.equal(result.status, status, result.stderr);
            if (status === 1) assert.match(result.stderr, /Symlinked.*linked\.spec\.ts/);
            assert.match(p.commands(), /discovery.yaml run --rm --no-deps/);
            assert.doesNotMatch(p.commands(), /build web|docker run | up -d |db:migrate|bin\/report/);
            assert.equal(fs.readFileSync(report, 'utf8'), 'previous report');
        }
        refused(3);
        if (runner === 'playwright') {
            fs.writeFileSync(path.join(suite, 'failure.js'), 'throw Error("failing spec")');
            fs.symlinkSync('failure.js', path.join(suite, 'linked.spec.ts'));
            refused(1);
            fs.writeFileSync(path.join(suite, 'valid.spec.ts'), '');
            refused(1);
            fs.mkdirSync(path.join(suite, 'specs'));
            fs.renameSync(path.join(suite, 'linked.spec.ts'), path.join(suite, 'specs/linked.spec.ts'));
            fs.renameSync(path.join(suite, 'failure.js'), path.join(suite, 'specs/failure.js'));
            fs.writeFileSync(path.join(suite, '.gitignore'), 'specs/\n!specs/linked.spec.ts\n');
            refused(1);
        }
    }
});

test('rejects a mismatched or malformed Core selection before any services', t => {
    const p = project(t);
    assert.equal(p.run(['--demo']).status, 0);
    const saved = fs.readFileSync(p.profile, 'utf8');
    for (const changed of [saved.replace('1 demo', '2 demo'), saved.replace('1 demo', '1 application'),
        saved.replace('managed', 'external'), saved.replace(fs.realpathSync(p.root), p.app), saved + 'extra\n']) {
        fs.writeFileSync(p.profile, changed);
        p.clear();
        assert.equal(p.run([], coverage).status, 1);
        assert.equal(p.commands(), '');
    }
});

test('failed demo and application installs preserve the last successful selection', t => {
    const p = project(t);
    for (const [first, second, failAt] of [[[], ['--demo'], 'exec -T -w /workspace/suite -e MARKO_EDITOR_PASSWORD runner node -'], [['--demo'], [], 'port web 8080']]) {
        assert.equal(p.run(first).status, 0);
        const before = fs.readFileSync(p.profile, 'utf8');
        assert.equal(p.run(second, './install.sh', { FAIL_AT: failAt }).status, 1);
        assert.equal(fs.readFileSync(p.profile, 'utf8'), before);
    }
});

test('only a failed replacement of the selected project blocks its session until reinstall', t => {
    const p = project(t);
    const second = path.join(p.root, 'second');
    fs.cpSync(p.app, second, { recursive: true });
    const install = env => p.run([], './install.sh', { MARKO_APP: second, ...env });
    assert.equal(p.run([]).status, 0);
    const before = fs.readFileSync(p.profile, 'utf8');
    assert.equal(install({ FAIL_AT: 'build web report' }).status, 1);
    assert.equal(install({ COMPOSE_PROJECT_NAME: 'other', FAIL_AT: 'port web' }).status, 1);
    assert.match(p.run([], coverage).stderr, /No managed suite/);
    for (const stage of ['up -d', 'port web']) {
        assert.equal(install({ FAIL_AT: stage }).status, 1);
        assert.equal(fs.readFileSync(p.profile, 'utf8'), before);
        p.clear();
        for (const command of [coverage, './bin/report']) {
            const result = p.run([], command);
            assert.equal(result.status, 1);
            assert.match(result.stderr, /session unavailable.*install\.sh/);
            assert.doesNotMatch(result.stderr, /http:|bin\/report/);
        }
        assert.equal(p.commands(), '');
        assert.equal(fs.existsSync(path.join(p.root, 'coverage')), false);
        assert.equal(p.run([]).status, 0);
        assert.match(p.run([], coverage).stderr, /No managed suite/);
    }
});

test('report restores the installed application and project and rejects conflicting overrides', t => {
    const p = project(t);
    assert.equal(p.run([], './install.sh', { COMPOSE_PROJECT_NAME: 'custom-b' }).status, 0);
    p.clear();
    const conflict = { COMPOSE_PROJECT_NAME: 'custom-a' };
    assert.match(p.run([], coverage, conflict).stderr, /COMPOSE_PROJECT_NAME=custom-b \.\/bin\/report/);
    const refused = p.run([], './bin/report', conflict);
    assert.equal(refused.status, 1);
    assert.match(refused.stderr, /COMPOSE_PROJECT_NAME differs/);
    assert.equal(p.commands(), '');
    const report = p.run([], './bin/report', { MARKO_APP: undefined });
    assert.equal(report.status, 0, report.stderr);
    assert.ok(p.commands().includes(p.app + ' | docker compose'));
    assert.match(p.commands(), /export from custom-b/);
});

test('a damaged external runner can only be repaired for the installed application', t => {
    const p = project(t);
    assert.equal(p.run([]).status, 0);
    const saved = fs.readFileSync(p.profile, 'utf8');
    const damaged = saved.replace('cypress external', 'broken external');
    fs.writeFileSync(p.profile, damaged);
    const other = path.join(p.root, 'another application');
    fs.cpSync(p.app, other, { recursive: true });
    p.clear();
    const refused = p.run([], './install.sh', { MARKO_APP: other });
    assert.equal(refused.status, 1);
    assert.match(refused.stderr, /same target/);
    assert.equal(p.commands(), '');
    assert.equal(fs.readFileSync(p.profile, 'utf8'), damaged);
    assert.equal(p.run([]).status, 0);
    assert.equal(fs.readFileSync(p.profile, 'utf8'), saved);
});

test('demo recovery requires a local target and never overwrites an unrecognized owner', t => {
    const p = project(t);
    assert.equal(p.run(['--demo']).status, 0);
    const saved = fs.readFileSync(p.profile, 'utf8');
    for (const record of [saved.replace(fs.realpathSync(p.root), p.app), saved + 'another target\n', 'corrupt\n']) {
        fs.writeFileSync(p.profile, record);
        p.clear();
        assert.equal(p.run(['--demo', '--playwright']).status, 1);
        assert.equal(p.commands(), '');
        assert.equal(fs.readFileSync(p.profile, 'utf8'), record);
    }
    fs.writeFileSync(p.profile, saved.replace('cypress', 'broken'));
    assert.equal(p.run([], coverage).status, 1);
    assert.equal(p.run(['--demo']).status, 1, 'a damaged selection requires an explicit runner');
    assert.equal(p.run(['--demo', '--playwright']).status, 0);
    assert.equal(p.run(['--runner=playwright'], coverage).status, 0);
    fs.writeFileSync(p.profile, 'v1 demo twig playwright ' + p.pin + '\n');
    assert.equal(p.run(['--demo', '--cypress']).status, 0);
    assert.equal(p.run(['--runner=cypress'], coverage).status, 0);
});
