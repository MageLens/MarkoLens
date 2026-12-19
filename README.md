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

The test builds a standalone copy of `compose/` before creating a temporary application. It runs both locked Marko 0.18 drivers with their default and custom template suffixes. The route renders two footers, one selected by short name and one by the original module's full name. Chromium checks the page twice, then opens the offline report. Each run verifies line counts, conditional attributes, startup rendering, unchanged sources and rejection of stale results.

## How it works

Marko resolves both short and qualified template names. Each physical file appears once in the report. [MageLens/TwigCodeCoverage](https://github.com/MageLens/TwigCodeCoverage) maps Twig source lines, references and fingerprints using the application's Twig environment. A Marko runtime adapter records executed Twig nodes. Latte uses a compiler pass for both inventory and counters. The report merges request records across fresh and cached renders and checks source hashes.

The repository layout follows [MageLens](https://github.com/MageLens/MageLens). The distinction between execution and markup presence follows [MagentoTemplateCoverage](https://github.com/MageLens/MagentoTemplateCoverage).
