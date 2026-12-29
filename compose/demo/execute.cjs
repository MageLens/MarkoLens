// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

const [runner, selection] = process.argv.slice(2);
require('@magelens/core/coverage-command/v1').executeSuite(runner, selection, {
    native: true, directory: '/app/database', args: ['--output=/tmp/test-results'],
    cypress: {reporter: 'junit', reporterOptions: {mochaFile: '/app/database/results.xml'}}
});
