// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const command = require('@magelens/core/coverage-command/v1');
const runner = process.argv[2];
command.discoverForCommand(process.argv[3], () => {
    if (runner === 'playwright') return command.playwrightSelection();
    const { e2e } = require('./cypress.config.cjs');
    return command.discoverSpecs(runner, {
        patterns: e2e.specPattern, exclude: e2e.excludeSpecPattern ?? '*.hot-update.js'
    });
});
