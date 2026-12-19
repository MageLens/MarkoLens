# MarkoLens

MarkoLens shows which Twig or Latte template lines a browser test executed in a [Marko PHP](https://github.com/marko-php/marko) application. It produces an offline HTML report and a JSON summary with project-relative source paths and hit counts.

## Run against your application

Follow the [Compose quick start](compose/README.md). You can copy `compose/` on its own. It contains the complete build context and runtime. Docker mounts the application read-only when the server starts.

## Run the end-to-end test

Use Docker Compose v2 or newer, Bash, Node.js 22 or 24, PHP 8.6, Composer 2 and unzip.

```sh
npm ci
npx playwright install --with-deps chromium
npm test
```

The test builds a standalone copy of `compose/` before creating a temporary application. The same catalog module in `tests/fixture/` runs with each of the two locked Marko 0.18 drivers. A real route renders a price, skips a sold-out message and includes a footer. Chromium verifies the page twice, then opens the offline report. The test checks line counts for both visits, an unused view, unchanged sources and rejection of stale results.

## How it works

Marko's template resolver chooses the active files. MarkoLens compiles them once to inventory measurable lines. A Twig node visitor or Latte compiler pass inserts counters into generated PHP. Rendering a template increments the counters even when the engine reuses compiled code. The report merges the request records against the inventory and checks source hashes.

The repository layout follows [MageLens](https://github.com/MageLens/MageLens). The distinction between execution and markup presence follows [MagentoTemplateCoverage](https://github.com/MageLens/MagentoTemplateCoverage).
