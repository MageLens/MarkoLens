<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# Testing MarkoLens

Run commands from the repository root. The [Compose guide](../compose/README.md) covers running the demo and measuring an application.

## Run the end-to-end test

Use Docker Compose v2 or newer, Bash, curl, OpenSSL, tar, Node.js 22 or 24, PHP 8.6, Composer 2 and unzip.

```sh
npm ci
if [ "$(uname -s)" = Linux ]; then npx playwright install-deps chromium; else npx playwright install chromium; fi
npm test
```

The test builds a standalone copy of `compose/` before creating a temporary application. It runs both locked Marko 0.18 drivers with their default and custom template suffixes. Each run first serves the application through its own `public/index.php` without coverage. On Linux the test installs Chrome for Testing through Core using the same pin as the demo. Other hosts use Playwright Chromium. The browser then checks that the fresh and cached responses under coverage match that HTML exactly.

See the [integration scenarios](scenarios.md) for what each fixture checks. The Twig fixture checks that uploads bypass a hoisted `fetch` function and application wrappers around `fetch` and `JSON.stringify`. It also imports a module with a local `crypto` binding and verifies that executing modified PHP invalidates the run even after the file is restored.

The [application session test](application-session.sh) pauses installation before the port lookup, attempts to install another application, then verifies that the saved selection, HTTP response and report still match the first application. It also checks that a second checkout with the same default project name cannot replace the server, advertise its URL or export its coverage.

The test then forces a port lookup failure after Compose replaces a running application. It checks the response on the reused port and verifies that both commands block the interrupted session. Finally, it runs two projects side by side and checks that the advertised URL and exported source files belong to the same application.

A fresh server then instruments Playwright's trace viewer without loading it in the browser. The [bundle test](bundles.mjs) sends two overlapping 34 KB snapshots from a separate script, simulates 259 more documents and replays the original snapshots. It checks that each document contributes its hits once and the unused bundles stay uncovered.

## Demo reports in CI

The [demo workflow](../.github/workflows/demo-reports.yml) runs all [four combinations](../compose/README.md#run-the-demo) on pull requests, pushes to `main` and manual dispatch. The workflow checks the four native test outcomes, five upstream templates, PHP controller hits, JavaScript statement and branch counts and matching source hashes and counters across runners. PHP and JavaScript must also agree across view engines. Before assembling the site, Core verifies the Cypress regression results, pinned Chrome version and build provenance. Download the combined `markolens-demo-reports` artifact and open `index.html` to review a pull request offline.

Successful runs on `main` publish the four reports and README badges to GitHub Pages. Select **GitHub Actions** as the Pages source in the repository settings before the first deployment. Pull requests only produce artifacts. Rerun all four jobs together to assemble a new set of reports from one attempt.

To update the sample tests, review and publish the new [MarkoSampleTests](https://github.com/MageLens/MarkoSampleTests) revision first. Put its full commit ID in `compose/demo/samples.commit`. Update the expected journeys in `compose/demo/verify.php` and the report checks in `tests/demo/assemble-site.cjs` when their behavior changes.

## Repository checks

```sh
npm run check:copyright
npm ci --prefix compose/javascript --ignore-scripts
npm ci --prefix compose/report --ignore-scripts
node --test tests/copyright.test.cjs tests/demo/*.test.cjs tests/coverage-command.test.cjs
```

The [copyright checker](check-copyright.cjs) verifies tracked files. Stage new files before running it. JSON, lockfiles, Twig and Latte templates use adjacent `.license` files to preserve source line numbers.
