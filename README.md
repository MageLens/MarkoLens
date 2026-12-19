# MarkoLens

MarkoLens shows which Twig or Latte template lines a browser test executed in a [Marko PHP](https://github.com/marko-php/marko) application. It produces an offline HTML report and a JSON summary with project-relative source paths and hit counts.

## Run against your application

Follow the [Compose quick start](compose/README.md). You can copy `compose/` on its own. It contains the complete build context and runtime. Docker mounts the application read-only when the server starts.

## Run the end-to-end test

Use Docker Compose v2 or newer, Bash, curl, Node.js 22 or 24, PHP 8.6, Composer 2 and unzip.

```sh
npm ci
npx playwright install --with-deps chromium
npm test
```

The test builds a standalone copy of `compose/` before creating a temporary application. It runs both locked Marko 0.18 drivers with their default and custom template suffixes. Each run first serves the application through its own `public/index.php` without coverage. Chromium then checks that the fresh and cached responses under coverage match that HTML exactly.

The controller resolves an engine to render a partial. In Twig, a named or anonymous inline template includes the partial. The report must count the included file and omit the inline template. The main view renders two footers, one selected by short name and one by the original module's full name. Seven scenarios check how Marko shares engines and views.

- `.twig` shares a Twig environment. The main view sees the global that the controller sets before rendering the partial.
- `.transient.twig` and `.latte` use separate engines for each resolution. The controller's Twig global stays local to the partial.
- `.html.twig` and `.html.latte` reuse a view that rendered a footer during boot. The engine bound as `catalog.preview` and the view's engine both contribute hits.
- `.factory.twig` and `.factory.latte` use a view factory that creates a private engine for each view. Only the Twig view's engine has the `short_day` filter required by the hours template.

The tests verify individual line counts, conditional attributes, ordinary and grouped Twig includes, a macro named `include`, unchanged sources and rejection of stale results.

## How it works

Marko resolves both short and qualified template names. Each physical file appears once in the report. [MageLens/TwigCodeCoverage](https://github.com/MageLens/TwigCodeCoverage) maps Twig source lines, references and fingerprints using the application's Twig environment. A Marko runtime adapter records executed Twig nodes. Latte uses a compiler pass for both inventory and counters. The report merges request records across fresh and cached renders and checks source hashes.

The repository layout follows [MageLens](https://github.com/MageLens/MageLens). The distinction between execution and markup presence follows [MagentoTemplateCoverage](https://github.com/MageLens/MagentoTemplateCoverage).
