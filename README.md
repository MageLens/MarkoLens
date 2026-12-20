<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# MarkoLens

MarkoLens shows which PHP lines, JavaScript statements and Twig or Latte template lines a browser test executed in a [Marko PHP](https://github.com/marko-php/marko) application. Its offline report uses the [MageLens directory and source pages](https://github.com/MageLens/MageLens/tree/v1.11.1/compose/bin/combined-report) and [Core coverage components](https://github.com/MageLens/Core/tree/v0.3.0/shared-coverage). The JSON summary contains project-relative source paths and hit counts.

[**Explore the demo reports**](https://magelens.github.io/MarkoLens/) · [Sample tests](https://github.com/MageLens/MarkoSampleTests) · [CI artifacts](https://github.com/MageLens/MarkoLens/actions/workflows/demo-reports.yml)

<!-- coverage-badges:start -->
[![PHP lines](https://magelens.github.io/MarkoLens/php.svg)](https://magelens.github.io/MarkoLens/)
[![JavaScript statements](https://magelens.github.io/MarkoLens/js.svg)](https://magelens.github.io/MarkoLens/)
[![Twig template lines](https://magelens.github.io/MarkoLens/twig.svg)](https://magelens.github.io/MarkoLens/)
[![Latte template lines](https://magelens.github.io/MarkoLens/latte.svg)](https://magelens.github.io/MarkoLens/)
<!-- coverage-badges:end -->

## Try the Admin Panel demo

With Docker Compose v2, Bash, Git and tar, run the following from this checkout.

```sh
cd compose
./install.sh --demo
```

Open `coverage/index.html`. The installer fetches the [pinned MarkoSampleTests commit](compose/demo/samples.commit), installs [Marko Admin Panel](https://packagist.org/packages/marko/admin-panel) 0.18.0 in a disposable project and runs four browser tests. Each test prepares its own data. PHP, Composer, Node and the browser run in containers.

| Templates | Cypress | Playwright |
| --- | --- | --- |
| Twig | `./install.sh --demo` | `./install.sh --playwright --demo` |
| Latte | `./install.sh --latte --demo` | `./install.sh --latte --playwright --demo` |

Run `./bin/run-coverage` to repeat the last successful demo with a fresh database. [See the demo instructions](compose/README.md#run-the-demo) for setup, report paths and recovery.

The tests cover guest redirection, permission-filtered navigation, the [one-time message behavior fixed in Marko #1183](https://github.com/marko-php/marko/pull/1183) and filtering article drafts. The sample module contributes a dashboard widget through Marko's widget API. It supplies the browser script because the upstream pages have no JavaScript.

| Measurement | Demo scope | Example to open |
| --- | --- | --- |
| PHP lines | Admin Panel and the sample module | `LoginController.php` shows the successful login path and missed error paths. |
| JavaScript statements | The widget's `public/drafts.js` | Filtering and clearing run the handler twice. The empty result message stays uncovered. |
| Template lines | All five upstream templates for the selected engine | `dashboard/index` shows the widget loop. `partials/flash` displays the notice once per sign-in. |

## Run against your application

Follow the [Compose quick start](compose/README.md). You can copy `compose/` on its own. It contains the PHP server and a separate report image. Only the server mounts the application, read-only. MarkoLens scans local PHP in `app/` and `modules/` and scripts in `public/`. Use [MARKOLENS_VENDOR_ROOTS](compose/README.md#php-and-javascript-coverage) to include selected Composer packages in PHP coverage. Reports include original source code.

## Initial support

The 63 integration scenarios use **Marko 0.18.0 on PHP 8.6.0** with one view driver at a time and Marko's standard module loaders for Twig 3.31.1 or Latte 3.1.11.

- Default and custom suffixes, shared and transient services, and factory-created views and engines are covered. Templates compiled during boot can record hits when rendered during a request. Boot-only renders stay uncovered.
- The tests cover loader switching, filesystem previews and attribution to the physical file selected by each resolver. Latte supports overrides that return the result of `parent::compile($name)` unchanged. It keeps application cache directories and supports disabled disk caching. Give distinct templates distinct cache IDs within one request.
- Coverage includes output expressions, dynamic attributes, `if` and `elseif` evaluations, loops and template includes. See [how hits are counted](compose/README.md#reading-the-report) and the [runtime boundaries](compose/README.md#runtime-boundaries) for the tested Twig and Latte behavior.

## Known limitations

These Latte customizations are outside the initial support boundary.

| Configuration | Effect and verified alternative |
| --- | --- |
| Engine has a private or protected `__clone()` [#3](https://github.com/MageLens/MarkoLens/issues/3) | Inventory cannot copy the engine, so the coverage server fails to start. The standard cloneable Latte engine works. |
| Loader preprocesses files in `getContent()` [#4](https://github.com/MageLens/MarkoLens/issues/4) | Rendering can succeed while export rejects unexpected line hits. For a fixed transformation, put the final source in the template file and use the standard loader. |

## Run the end-to-end test

Use Docker Compose v2 or newer, Bash, curl, Node.js 22 or 24, PHP 8.6, Composer 2 and unzip.

```sh
npm ci
npx playwright install --with-deps chromium
npm test
```

The test builds a standalone copy of `compose/` before creating a temporary application. It runs both locked Marko 0.18 drivers with their default and custom template suffixes. Each run first serves the application through its own `public/index.php` without coverage. Chromium then checks that the fresh and cached responses under coverage match that HTML exactly.

Sixty-three scenarios check how Marko shares engines, views and loaders. In the catalog page scenarios the controller resolves an engine to render a partial. In Twig, a named or anonymous inline template includes the partial. The report must count the included file and omit the inline template. The main view renders two footers, one selected by short name and one by the original module's full name.

- `.twig` shares a Twig environment. The main view sees the global that the controller sets before rendering the partial. The controller checks that it still has the original `ChainLoader`, inspects the nested chain and adds a loader that includes the partial. An email shadows `catalog::unused` in the chain, so the original Marko template must stay uncovered.
- `.transient.twig` and `.latte` use separate engines for each resolution. The controller's Twig global stays local to the partial.
- `.html.twig` and `.html.latte` reuse a view that rendered a footer during boot. The engine bound as `catalog.preview` and the view's engine both contribute hits. Only the named Twig engine defines the partial's `preview_label` filter, `preview_message` function and `visible` test.
- `.factory.twig` and `.factory.latte` use a view factory that creates a private engine for each view. Only the Twig view's engine has the `short_day` filter required by the hours template. An email factory resolves another Marko engine and replaces its loader with a filesystem loader.
- `.restored.twig` and `.restored.latte` save the original loader and render a footer during boot. The controller previews that file through a filesystem loader with the same cache key, restores the saved loader and renders the page. Boot and filesystem previews must contribute no hits.
- `.retained.twig` stores a `TemplateWrapper` during boot. The view renders that object through `{{ include(footer) }}`. A third request also calls its `render()` method directly after a filesystem preview. That call adds one hit on each of the first two lines and none on the loop body.
- `email-lines.twig` and `email-same.twig` use a second resolver with a `.email.twig` suffix. Its `catalog::unused` hits line 1 or line 6 of `unused.email.twig`, respectively. The second case uses a wrapper saved during boot. Line 6 of `unused.twig` stays uncovered in both runs.
- `email-lines.latte` and `email-same.latte` check the same two line mappings for `unused.email.latte`. The latter also renders a retained Latte template after switching back to the default resolver. The ordinary `unused.latte` stays uncovered.
- `cache-id.latte` renders `catalog::partial` through two resolvers with prefixed, suffixed and opaque cache IDs. Each request must hit line 1 of `partial.latte` and line 2 of `partial.email.latte` once each.
- `clone.latte` and `clone-both.latte` render a clone alone or alongside the original. Each pair of requests must record two or four hits respectively, including after a loader switch. Cloned filesystem previews add no hits.
- `boot.latte` retains both partials during boot. A prebuilt engine warms the email partial through the filesystem and Marko before entering the container. The final pair of requests first uses that engine during module discovery. Only request-time renders of the retained templates and their clones count. The boot-only `unused.latte` stays uncovered.
- `cache-page.latte` and `cache-email.latte` alternate resolvers in both orders with the same opaque ID, separate cache directories and auto-refresh disabled. `cache-same.latte` repeats both orders with identical files and auto-refresh enabled. Each physical file gets one hit on its own turn.
- `cache-file.latte` checks that `getCacheFile()` predicts the file written by `warmupCache()` and that disabled caching stays disabled.
- `inventory.latte` leaves a filesystem loader on the shared view engine until the controller restores Marko's loader. The inventory must retain the view's custom function and filter and leave the preview loader in place.
- `nested.latte` compiles another template on the same and separate engines, including a failed nested compile. The one-line partial must have only line 1 in the report. The page still covers 14 of 20 lines.
- `override.latte` inspects the index template's syntax tree before calling `parent::compile()`. A later compiler pass clones the root, head and main body. A second engine generates the index PHP. Each response must match plain Marko's HTML, the second request must use the disk cache, and the report must match the standard engine's line counts. Separate inventory checks cover recursive previews on fresh engines, direct PHP generation, a static replacement and rejection of an override that inspects one footer but returns the other.
- `directives.latte` checks `while`, `n:while`, `iterateWhile`, `n:attr` and `n:class`, including skipped bodies, post-test loops, omitted attributes and several evaluations on one line. The page covers 27 of 35 lines.
- `repository.twig` and `repository.latte` resolve `catalog::footer` through a repository containing only `original/catalog` before rendering the ordinary page. The extra hits belong to the original module's footer. A final request only renders the ordinary page.
- `marko-first.twig` and `filesystem-first.twig` load the same footer with identical cache keys in opposite orders. Tests compare `_self`, `TemplateWrapper::getTemplateName()`, the complete HTML and exact line counts across fresh and cached requests.
- `embed.twig` takes opposite branches in an embedded block. The two requests must produce 2, 2, 1 and 1 hits on lines 1, 3, 4 and 6 of `index.twig`. The overridden parent block stays uncovered. `nested-embed.twig` adds a second embed containing another embed and renders the panel both in the page and through `renderBlock()`. Filesystem and inline previews repeat the output without adding hits.
- `inline-marko-first.twig` and `inline-filesystem-first.twig` call `template_from_string()` while rendering the footer through both loaders. After two requests, only the Marko renders count, with 6, 2 and 4 hits on the three footer lines in either order.
- `inline-before.twig` and `inline-after.twig` create an inline template before or after saving a Marko wrapper for inclusion in the page. A third request catches an inline syntax error and checks that Twig restored the original loader. Both orders must return identical HTML and cover 27 of 36 lines.
- `block-marko.twig` and `block-filesystem.twig` call `renderBlock()` through the other loader while the outer template is running. Only the Marko side counts. Both variants check identical and distinct cache keys and retry after a nested exception.
- `macro-marko.twig` and `macro-filesystem.twig` import a macro through the other child of the same chain. `macro-owner.twig` also repeats the call, shadows the alias inside an ordinary block and passes a `_self` macro as an argument. A later `renderBlock()` call reuses the page's import.
- `macro-block-marko.twig` and `macro-block-filesystem.twig` dispatch local blocks inside an imported macro. A block explicitly targeted at the outer template follows its own loader. Both orders check nested calls, a nested block declaration and recovery after an exception.
- `macro-inline-marko.twig` and `macro-inline-filesystem.twig` import macros through two loaders from an anonymous or named inline template. Only the macro selected through Marko counts, including when both aliases share a wrapper.
- `wrapper-filesystem.twig` and `wrapper-marko.twig` keep a Marko footer wrapper while changing the loader chain. The first two requests must produce 2, 2 and 4 footer hits. The remaining requests cover direct calls, nested chains, a theme with and without an override, a failed filesystem preview and the original loader.
- `coalesce.twig` checks `??` on macros accessed through `import`, `from` and `_self`. It also counts ordinary and nested calls, `|default` and `?:`. A macro checked only with `is defined` stays uncovered.
- `import-call.twig`, `import-only.twig`, `import-twice.twig` and `import-last.twig` include a template after one macro call, after an unused import, after calls through two aliases or before the import. Each case runs twice with `removeCache()` and twice without it. The include must run the template body once per request.
- `chain-array.twig`, `chain-iterator.twig` and `chain-generator.twig` reuse a saved wrapper after a filesystem preview. Every pair of requests adds 2, 2 and 4 footer hits. The generator case also checks repeated calls to `getLoaders()`, nested chains and an appended filesystem loader.
- `saved-marko.twig` and `saved-filesystem.twig` import a macro from a saved wrapper after a filesystem preview. Restoring the original loader directly or inside a materialized chain must count the macro once per request. Only the branch that also includes the wrapper may count the footer body.
- The `macro-list-*` and `macro-from-*` scenarios compare string imports with one-element lists and lists with a missing first candidate. They run in both loader orders with shared and distinct cache keys, then check recovery after failed imports and macro calls.
- `include-argument.twig` checks that two requests execute the macro, its `include()` argument and the included template four times each under `??`. `include-expressions.twig` checks nested calls, array access, direct and grouped calls, `?:`, `|default` and a skipped branch.

The standard Latte page scenarios render the same partial through Marko and a filesystem loader on one engine. Both loader orders must produce one hit per request. Requests with `?email=1` also render an unrelated filesystem email. Every request must count toward coverage and the email must stay out of the report.

The `.restored.twig` scenario also exercises a new theme-first `ChainLoader`, debug mode, changes to strict variables, boot ending on a filesystem-only chain and cache invalidation before the boot render. A template served by the theme must leave the corresponding Marko file uncovered.

Four more requests call `removeCache('catalog::footer')` in the controller, render the footer through Marko and render it again after changing loaders. The new loader either offers a theme override or lacks the footer entirely. Twig must reuse the first template in both cases. Including the page render, each request must add three hits on each of the first two footer lines and two on the loop body. All thirteen requests must match plain Marko's HTML and cover 27 of 36 lines.

The tests verify individual line counts, conditional attributes, ordinary and grouped Twig includes, a macro named `include` and unchanged sources. Chromium searches and sorts the offline directory tree, follows links and checks the hit counts on every source page against the JSON summary. Reusing the output directory with fewer templates must remove obsolete pages. A rejected export must preserve the previous report.

## How it works

[MageLens PCOV](https://github.com/MageLens/PCOV/tree/v2.1.4) records PHP execution for HTTP requests. MageLens's PHP report helper uses php-code-coverage to include unvisited files. Istanbul instruments copies of public scripts. The browser sends cumulative counters to the local coverage server. The directory view groups JavaScript statements by source line, while the JavaScript percentage counts statements individually.

Marko resolves both short and qualified template names. Each physical file appears once in the report. [MageLens/TwigCodeCoverage](https://github.com/MageLens/TwigCodeCoverage) maps Twig source lines, references and fingerprints using the application's Twig environment. A Marko runtime adapter records executed Twig nodes. Latte uses a compiler pass for both inventory and counters. The report merges request records across fresh and cached renders and checks source hashes.

The web image uses the same OpenTelemetry PHP extension as MageLens. MarkoLens compiles the canonical project-relative source path into Twig probes. Hooks observe which loader supplied each template and let Twig reuse its own classes and wrappers. Counters start immediately before HTTP request handling, so templates retained from boot can record later executions. The collector runs locally and installs no telemetry exporter.

Both images pin MageLens 1.11.1 by archive digest. The report image pins Core 0.3.0 by npm lockfile. MarkoLens passes verified source text and line hits to MageLens’s `scopedFile` and `writeTree`. Core supplies the overview, line states, metrics, templates, styles and browser script. See the [Core reuse review](docs/core-reuse.md) for the code shared with PHPLens and MageLens and the proposed extraction order.

## Demo reports in CI

[Demo reports](.github/workflows/demo-reports.yml) runs the same four installer commands on pull requests, pushes to `main` and manual dispatch. The workflow checks the four native test outcomes, five upstream templates, PHP controller hits, JavaScript statement and branch counts and matching source hashes and counters across runners. PHP and JavaScript must also agree across view engines. Download the combined `markolens-demo-reports` artifact and open `index.html` to review a pull request offline.

Successful runs on `main` publish the four reports and README badges to GitHub Pages. Select **GitHub Actions** as the Pages source in the repository settings before the first deployment. Pull requests only produce artifacts. Rerun all four jobs together to assemble a new set of reports from one attempt.

To update the sample tests, review and publish the new [MarkoSampleTests](https://github.com/MageLens/MarkoSampleTests) revision first. Put its full commit ID in `compose/demo/samples.commit`. Update the expected journeys in `compose/demo/verify.php` and the report checks in `tests/demo/assemble-site.cjs` when their behavior changes. Run `node --test tests/demo/*.test.cjs` for installer checks.

## Copyright and license

MarkoLens is distributed under the [Elastic License 2.0](LICENSE). Third-party dependencies retain their own licenses.

Run `npm run check:copyright` after staging new files. The [MageLens checker](https://github.com/MageLens/MageLens/blob/v1.11.1/tests/check-copyright.cjs) verifies tracked files and their notices. JSON, lockfiles, Twig and Latte templates use adjacent `.license` files so the original template line numbers stay unchanged. Run `node --test tests/copyright.test.cjs` to test the checker.
