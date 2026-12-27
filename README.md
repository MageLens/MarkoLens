<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# MarkoLens

See which **PHP lines, JavaScript statements and Twig or Latte templates** your browser tests exercise in a [Marko](https://github.com/marko-php/marko) application. Open an offline report, search for a file and follow the hits back to the original source.

[**Explore the demo reports**](https://magelens.github.io/MarkoLens/) · [Sample tests](https://github.com/MageLens/MarkoSampleTests) · [Download reports from CI](https://github.com/MageLens/MarkoLens/actions/workflows/demo-reports.yml)

<!-- coverage-badges:start -->
[![PHP lines](https://magelens.github.io/MarkoLens/php.svg)](https://magelens.github.io/MarkoLens/)
[![JavaScript statements](https://magelens.github.io/MarkoLens/js.svg)](https://magelens.github.io/MarkoLens/)
[![Twig template lines](https://magelens.github.io/MarkoLens/twig.svg)](https://magelens.github.io/MarkoLens/)
[![Latte template lines](https://magelens.github.io/MarkoLens/latte.svg)](https://magelens.github.io/MarkoLens/)
<!-- coverage-badges:end -->

## Try it with Marko Admin Panel

From a checkout, run the demo with Docker Compose v2, Bash, Git, curl, OpenSSL and tar. PHP, Node and the browser run in containers.

```sh
cd compose
./install.sh --demo
```

Open **`coverage/index.html`**. Search for `drafts.js` to see which filter behavior the tests missed, or open `LoginController.php` to inspect the sign-in flow.

The demo uses Twig and Cypress by default. Add `--latte` or `--playwright` to switch either one. Run `./bin/run-coverage` to repeat the demo with a fresh database.

## Measure your application

From `compose/`, point MarkoLens at an installed local test project.

```sh
export MARKO_APP=/absolute/path/to/your/marko-project
./install.sh
```

Run your tests against the printed URL, then run `./bin/report` before `docker compose down`. Open `coverage/index.html` or read `coverage/coverage-summary.json`. The report includes your source code.

[Setup and coverage scope](compose/README.md) · [Reading the report](compose/README.md#reading-the-report) · [Known limitations](compose/README.md#known-limitations) · [Contributing and tests](tests/README.md) · [Elastic License 2.0](LICENSE)
