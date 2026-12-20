<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# What PHPLens, MarkoLens and MageLens can share

Start with PHP line mapping and the JavaScript coverage checks. These have working implementations and measurable compatibility criteria across all three projects. Keep each project's application discovery, browser integration and deployment workflow local.

This review covers [PHPLens f0889b4](https://github.com/MageLens/PHPLens/tree/f0889b435ec314f85c4a54a123bb290d2d2e95f3), this MarkoLens implementation, [MageLens 5e20da9](https://github.com/MageLens/MageLens/tree/5e20da9b4afe2059c74bc219d2cf25f10ddcf460) and [Core ec9fcfe](https://github.com/MageLens/Core/tree/ec9fcfe32991ec289b84b8819d5ba0dcbc2d9cc9). Paths below are relative to each repository root.

## Already shared

[Core shared coverage](https://github.com/MageLens/Core/tree/v0.3.0/shared-coverage) provides JavaScript and template adapters, line states, hierarchy totals, directory data, Mustache templates, styles and the offline browser. PHPLens pins Core v0.1.0. MageLens and MarkoLens pin v0.3.0. Check PHPLens against the newer version before relying on its API.

MarkoLens currently downloads the pinned MageLens release in both Docker builds. The web image takes its PHP report helper. The report image takes the directory and source page writers, plus modules those writers import. Moving those reusable parts to Core would allow MarkoLens to drop both MageLens archive downloads.

## Recommended extraction order

### 1. PHP coverage data

[PHPLens report-data.php](https://github.com/MageLens/PHPLens/blob/f0889b4/docker/php/report-data.php) and [MageLens report-data.php](https://github.com/MageLens/MageLens/blob/5e20da9/compose/docker/php/report-data.php) implement the same PHP token filter and original-source checks. MageLens also keeps hits by test. [MarkoLens PhpCoverage](../compose/src/PhpCoverage.php) already calls the MageLens aggregate helper.

Move the token filter, source validation, php-code-coverage range expansion and unvisited-file discovery together. Accept verified source paths, SHA-256 digests, runtime-to-source path mappings and raw PCOV data grouped by test. An aggregate HTTP run is one group. Return executable lines with their covering test IDs. Consumers can derive binary hit counts or attribution. Remove the hard-coded `src/` prefix from the shared input.

Core currently ships npm packages. Publish the PHP component through a separately installable Composer package or a versioned PHP directory with its own Composer metadata. Keep the PCOV extension, PHP-FPM hooks, Marko router, cache manifests and request lifetimes with their owners.

### 2. Istanbul scope, baselines and validation

Compare [PHPLens scope](https://github.com/MageLens/PHPLens/blob/f0889b4/bin/javascript-scope.cjs) and [MageLens scope](https://github.com/MageLens/MageLens/blob/5e20da9/compose/bin/javascript-scope.cjs), then their [Shopware](https://github.com/MageLens/PHPLens/blob/f0889b4/bin/report-browser.cjs) and [Magento](https://github.com/MageLens/MageLens/blob/5e20da9/compose/bin/report-browser.cjs) report scripts. Both check scope, counter locations, required assets and zero-hit baselines. [MarkoLens preparation](../compose/javascript/prepare.cjs) creates the same Istanbul baseline. Its [receiver](../compose/src/JavaScript.php) reconstructs counters against server-owned maps.

Move the common operations into a versioned JavaScript tool. Accept a resolved source list, parser options, documented exclusions and required files. Return instrumented text and the baseline for each path. Verify run identity, source hashes and counter shapes before merging. Distinguish cumulative snapshots of one document from independent documents or tests. Use Core's existing JavaScript adapter for presentation.

Keep Shopware TypeScript and build steps, Magento theme and library selection, and Marko's static route and browser transport local. These determine how a file reaches the browser.

### 3. Report pages and badges

[PHPLens writeReport](https://github.com/MageLens/PHPLens/blob/f0889b4/bin/coverage/shopware-html.cjs) assembles pages itself. [MageLens writeTree](https://github.com/MageLens/MageLens/blob/5e20da9/compose/bin/combined-report/index.cjs) and [scopedFile](https://github.com/MageLens/MageLens/blob/5e20da9/compose/bin/combined-report/data.cjs) are imported directly by the [MarkoLens renderer](../compose/report/render.cjs).

Promote a directory and source page writer that accepts relative paths, a verified source reader, dimensions, metrics, help text and links. Keep existing report filenames and anchors configurable. Add the common PHP line adapter and counter details table beside Core's existing JavaScript adapter. Leave XML, template binding semantics and test attribution with the collectors.

[PHPLens badges](https://github.com/MageLens/PHPLens/blob/f0889b4/bin/badges.cjs), [MageLens badges](https://github.com/MageLens/MageLens/blob/5e20da9/compose/bin/badges.cjs) and the [MarkoLens site builder](../tests/demo/assemble-site.cjs) can share SVG escaping, sizing, accessible labels and percentage formatting. Callers choose units, colors, icons, README links and publishing policy.

## Migration checks

1. Capture small reference inputs from each repository. Cover an unvisited PHP file, mixed PHP and markup, an ignored line, two JavaScript statements on one line, reloads, a never-loaded script and stale source hashes.
2. Run current and shared code on those inputs. Compare original paths, executable lines, per-test ownership where available, statement, function and branch totals, and rejection of changed or unknown files.
3. Smoke-test offline navigation and source links with both browser runners. Check the existing JSON keys and README badge URLs. A JavaScript statement percentage must stay separate from the directory's line percentage.
4. Publish a tagged Core prerelease, pin it in one consumer at a time and compare the real demo reports. Remove the old code and archive imports after parity. Keep application boot, fixture setup, runner selection and framework-specific discovery in each project.
