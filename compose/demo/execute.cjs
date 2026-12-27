// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const { spawnSync } = require('node:child_process');
const { readSelection } = require('@magelens/core/coverage-command/v1');
const [runner, selection, ...options] = process.argv.slice(2);
const { specs } = readSelection(selection, runner);
// Playwright takes regular expressions on absolute file paths. Cypress
// accepts a comma-separated list relative to the native project.
const filters = runner === 'playwright'
    ? specs.map(file => '/' + file.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$')
    : ['--spec', specs.join(',')];
const result = spawnSync('npm', ['test', '--', ...options, ...filters], { stdio: 'inherit' });
if (result.error) throw result.error;
process.exitCode = result.status ?? 1;
