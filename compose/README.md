<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# Measure Marko PHP, JavaScript and template coverage

Use a disposable local test application with dependencies already installed. The project needs its standard `public/`, `storage/` and `vendor/` directories. Use test credentials and services. Application code runs normally and can still write to external databases.

## Run the demo

Use Bash, Git, tar and Docker Compose v2. From this directory, choose a command.

| Template engine | Cypress | Playwright |
| --- | --- | --- |
| Twig (default) | `./install.sh --demo` | `./install.sh --playwright --demo` |
| Latte | `./install.sh --latte --demo` | `./install.sh --playwright --latte --demo` |

The installer fetches [MarkoSampleTests](https://github.com/MageLens/MarkoSampleTests) at the [pinned commit](demo/samples.commit) and extracts only the selected native project under `.runtime/<commit>/Test/`. It installs Marko Admin Panel 0.18.0 with the matching view package from the Composer lockfile. Both runners use Chrome for Testing. No host PHP, Composer, Node or browser installation is needed.

The demo ignores any existing `MARKO_APP`. Each run uses a separate Compose project and a temporary SQLite database. The suite supplies a menu, a login notice and a dashboard widget with a draft filter. The demo adds `marko/admin-panel` to the PHP scope. Before a signed-in journey it prepares a test editor through PHP CLI, outside measured requests. All five measured templates come from the installed panel. The temporary application, credentials, database and containers are removed on exit.

Open the printed `coverage/index.html` path or inspect `coverage/coverage-summary.json`. Search for `partials/flash` to see the notice render on login and disappear on reload. Follow the login in `LoginController.php` and the widget loop in `dashboard/index`. Open `public/drafts.js` to see the filter run twice. The empty result message remains uncovered.

Run `./bin/run-coverage` to reuse the last successful demo selection and its local suite without fetching the sample repository again. Reinstall with `--demo` to switch combinations or pick up a new pin. Installation stops if an existing copy differs from the selected commit. Move that copy aside to reinstall or rerun it with `./bin/run-coverage`. Successful exports replace the previous report, so save a copy of `coverage/` before switching if you want to compare runs.

## Tested configuration

The initial release covers **Marko 0.18.0 on PHP 8.6.0** with one standard Marko view driver, either `marko/view-twig` with Twig 3.31.1 or `marko/view-latte` with Latte 3.1.11. The tests exercise default and custom suffixes, shared, transient and factory-created services, retained templates, loader switches and multiple resolvers with isolated cache identities. See [Reading the report](#reading-the-report) for measured constructs and [Runtime boundaries](#runtime-boundaries) for the limits of the integration.

## Known limitations

These specialized Latte configurations are tracked separately.

- **Non-cloneable engines** [#3](https://github.com/MageLens/MarkoLens/issues/3). A private or protected `__clone()` prevents inventory from copying the configured engine and stops startup. The standard cloneable Latte engine works.
- **Preprocessing in `ModuleLoader::getContent()`** [#4](https://github.com/MageLens/MarkoLens/issues/4). Inventory uses the standard module loader. If preprocessing shifts executable lines, requests can return HTTP 200 while export fails with `Unexpected template hit`. For a static change such as adding a leading line, save the transformed template on disk and use the standard loader. No workaround was verified for request-dependent transformations.

## Start the coverage server

From the directory containing `compose.yaml`, set the absolute application path, build both images and start the server.

```sh
export MARKO_APP=/absolute/path/to/your/marko-project
export MARKOLENS_UID="$(id -u)" MARKOLENS_GID="$(id -g)"
export COMPOSE_PROJECT_NAME=markolens
docker compose build web report
docker compose up --force-recreate --wait web
echo "http://$(docker compose port web 8080)"
```

With `MARKO_APP` set, `./install.sh` also builds both images and starts the server. Only `--demo` downloads sample tests.

Point your browser tests at the printed loopback URL. For a fixed port, set `MARKOLENS_PORT` before starting. The default image uses the pinned official PHP 8.6 CLI image. To supply additional extensions, set `PHP_IMAGE` to a compatible PHP 8.6 CLI base before building.

Rebuild existing images with `docker compose build web report` to install PCOV, Istanbul, the new report pages and the OpenTelemetry PHP hooks used by MageLens. The build verifies the source archive for version 1.5.0 by SHA-256 and compiles the extension in a separate stage. Custom bases need `phpize`, the PHP build tools and the official image's `$PHP_INI_DIR/conf.d` layout. MarkoLens uses the hooks locally and installs no telemetry exporter.

MarkoLens detects the installed Marko view module independently of `view.extension`, so a suffix such as `.html.twig` needs no extra setup. Docker installs the locked [TwigCodeCoverage](https://github.com/MageLens/TwigCodeCoverage) dependency in a separate build stage. The web application loads only its parser. The tools autoloader runs separately during export.

MarkoLens leaves engine lifetimes under Marko's control. It instruments Twig and Latte engines that use Marko's module loaders, including services registered under custom names and engines held by factory-created views. Separate engines keep their own state and contribute hits to the same report.

You can save a Marko loader during boot, switch to a filesystem loader and restore the original loader on the same engine. Only Marko renders count, even when both loaders refer to the same file.

MarkoLens installs its Latte compiler pass before the first Marko cache lookup or direct compile, including during boot and on engines created outside the container. When the module loader reads a template, MarkoLens validates the path supplied by that loader's resolver and embeds the project-relative path in the probes. The loader keeps its own cache ID, which can be opaque. MarkoLens separates the compiled Marko classes from filesystem previews. Cached templates, retained objects and clones keep their source across loader changes. Counters start immediately before HTTP request handling.

Latte keeps the application's cache directory, auto-refresh setting and choice to disable disk caching. If two resolvers use the same cache ID for different files in separate requests, keep their cache directories separate. Within one PHP request Latte can reuse an already loaded class, so different templates need distinct cache IDs.

For inventory, MarkoLens copies the configured Latte engine and installs a module loader using the default Marko resolver on that copy. The shared engine keeps its original loader. Each inventory compile collects only its own executable lines and verifies the resolved source path. Templates compiled by an extension during that compile get their own inventory entries when the resolver lists them.

Latte subclasses can override `compile($name)` and return the PHP from `parent::compile($name)` unchanged. Inventory counts the probes emitted for that PHP, even when a second engine handles `generate()`. A compiler pass can clone the syntax tree, and an override can inspect another tree or compile the same name recursively. Overrides that rewrite the generated PHP are outside the tested configuration.

Twig keeps the application's loaders and their order. Controllers can inspect a `ChainLoader`, add loaders or build a new chain around a saved Marko loader after boot. MarkoLens observes which loader supplies a cache key or source during each load. When an earlier theme loader serves a template, the corresponding Marko file stays uncovered.

When Marko and a filesystem loader return the same cache key, Twig can reuse the same compiled class and wrapper. The first compilation determines the visible `_self` and `getTemplateName()` values. MarkoLens preserves that identity in either loader order. After `removeCache()`, Twig can reuse a template without consulting the loader again. If a macro import loaded the template first, MarkoLens retains that selection for later aliases and includes.

MarkoLens tracks the loader that supplied each template. Displays, blocks and imported macro calls have separate execution scopes. For example, a filesystem preview can call a Marko block on the same template object. Only the Marko block adds hits. A macro's arguments run in the caller's scope, and the macro body uses the selection made at import. Returning or throwing an exception restores the enclosing scope. Temporary loader switches in `createTemplate()` or `template_from_string()` preserve active displays and saved wrappers.

Twig can compile a Marko template during boot and retain its `TemplateWrapper` for later use. MarkoLens adds probes at compilation and starts counting just before request handling. Rendering that wrapper during the request counts, including through `{{ include(footer) }}`. Boot renders contribute no hits.

An `import` or `from` with a list of candidates uses the loader that supplied Twig's winning template. That choice belongs to the macro alias. Importing a saved wrapper skips resolution, so MarkoLens checks the active execution or enclosing template, then the selection recorded for the current loader. This lets a restored Marko loader reuse a wrapper after a filesystem preview. Importing a macro alone does not run the template body.

Local `block('detail')` calls and nested block declarations inherit the macro's loader choice. An explicit `block('detail', template)` follows the selected template. Named and anonymous inline templates track their own macro aliases so file-backed macro calls can count even when the inline template compiles first. The inline source itself adds no lines to the report.

Wrapping the original loader in a new `ChainLoader` preserves an existing wrapper's selection. A subsequent lookup by name can still select a theme override. MarkoLens observes chain construction and `addLoader()`. When Twig calls `getLoaders()`, MarkoLens records the returned children in order, including those from iterators and generators. It never forces a lazy iterator to run or asks a loader to resolve a saved wrapper again.

Inventory reads Marko's own files and parses them with the application's view engine after boot. A named Twig engine may define filters, functions or `is` tests that the main view lacks. Inventory accepts these names without running them. The actual renderer validates them when compiling the template, so a typo in an unused template can go undetected. The runtime defers parser setup so controllers can register globals before the first render.

After the tests finish, export the results before stopping the container.

```sh
./bin/report
docker compose down
```

The export command runs [MageLens](https://github.com/MageLens/MageLens/tree/v1.11.1/compose/bin/combined-report) and [Core](https://github.com/MageLens/Core/tree/v0.3.0/shared-coverage) in a temporary Node container with no network access. The PHP server sends the verified sources and hit counts to the renderer. The renderer only mounts a temporary output directory. You need no local Node installation to export a report.

Open `coverage/index.html` or read `coverage/coverage-summary.json`. Keep the `combined/` directory alongside `index.html`. It holds the stylesheet, offline directory browser and source pages. To select a different output directory, run `./bin/report path/to/output`. The HTML includes the original PHP, JavaScript and template sources. Keep it private if your source is private.

Each successful export replaces `index.html`, `coverage-summary.json` and the entire `combined/` directory. Keep your own files outside `combined/`. If validation or rendering fails, the previous report stays in place.

## PHP and JavaScript coverage

PHP coverage includes `.php` files in `app/` and `modules/`. To add Composer packages, export a comma-separated list of package names before starting the server. For example, use `export MARKOLENS_VENDOR_ROOTS=marko/admin-panel,marko/admin-auth`. A missing package stops startup. The demo sets its own scope.

PCOV records each Marko HTTP request from boot through request handling. A PHP line counts once if any request reaches it. The startup inventory, command-line fixtures, static assets and JavaScript uploads do not add PHP hits. php-code-coverage discovers executable lines in unvisited files. Compiled views and other storage files stay outside the PHP scope.

Istanbul instruments standalone `.js` and `.mjs` files in `public/` in temporary storage. The server serves those copies at their original URLs. Unloaded files stay in the report with zero hits. Both scans skip hidden entries, symlinks, nested vendor directories, Node dependencies and common test directories. Browser spec files are excluded. Inline scripts, TypeScript, remote scripts and original sources behind compiled bundles are outside this scope.

The browser sends counters to `/__markolens/javascript` on the same origin. Each file sends its first snapshot after evaluation and batches later changes in microtasks. The receiver checks the run token, path, counter shape and values. It takes the highest count per counter in each document, then sums independent documents. Use a fresh browser context when recreating the server. Allow same-origin requests and wait for application activity to finish before exporting. A blocked upload, integrity check, interrupted script or early browser shutdown can leave hits missing. The browser console reports failed uploads. Keep the coverage server local.

## Reading the report

Choose a language for its file tree, or search all sources together. The JavaScript headline counts statements. The directory totals count distinct executable lines. A single line can contain several statements. Open the source page for function counts and branch alternatives.

For compatibility, the top-level `files` and `totals` in `coverage-summary.json` still describe templates. `php.files` and `php.totals` count PHP lines. `javascript.totals` counts statements. Each entry under `javascript.files` contains source line hits, metric totals and counters with their original locations.

### Template counts

- Search paths or sort by coverage, then select a file to see its original source. Both drivers use Core's HTML template badge. Paths retain the configured suffix.
- Positive counts indicate executed lines. Zero means the line was measured but never ran. Blank counts indicate unmeasured lines, including static markup.
- The collector measures output expressions, dynamic attributes, `if` and `elseif` evaluations, loops and template includes. A false condition counts when evaluated. A condition skipped because an earlier branch matched gets no hit. Counts add up across all probes on a line and all requests since startup. Totals count distinct source lines.
- Latte counts a loop once when execution reaches its opening directive, including a `while` loop with zero iterations. This also applies to `n:while`, `iterateWhile` and post-test loops. Expressions inside the body count each time they run. Each evaluation of `n:attr` or `n:class` counts once even when Latte omits the resulting attribute.
- Twig counts a multiline tag on its opening `{%` line and an output expression on its opening `{{` line. This includes constant expressions inside a `set` capture. An `apply` block counts the expressions in its body once per execution. Its generated output adds no extra hit.
- Twig calls such as `include('catalog::footer')` and `(include)('catalog::footer')` count on the function name's line, even inside a `set` assignment. Each evaluation adds one hit, including when `??` evaluates the same argument more than once. Calls skipped by a conditional expression get no hit. A macro declaration named `include` adds no executable line.
- Twig compiles an `embed` and its block overrides into the enclosing source file. Nested embeds inherit the enclosing render's eligibility, including when a block runs through `renderBlock()`. A parent block only gets hits if its own body runs.
- A macro body counts each time Twig executes it. In the tested Twig version, `ui.card(shop) ?? 'unknown'` can call the macro twice, once to check for null and again to produce the result. Checking `ui.card is defined` never runs the body.
- Twig sources without a file path, including named and anonymous `createTemplate()` strings, are omitted. Files rendered or included by those templates still count.
- Both drivers record canonical project-relative paths. Different engines can use the same logical name for different files. Aliases count together only when they resolve to the same physical path. For example, a second resolver can select `unused.email.latte` for `catalog::unused` while the default resolver selects `unused.latte`.
- The startup inventory uses the application's default resolver and qualified module names. A `.twig` inventory also discovers `.email.twig` files. Export rejects hits on project files or lines absent from the inventory. It also checks each inventoried path and source hash before publishing a report. Only local project files are eligible.
- The report includes active templates that no request rendered. It rejects a run with no requests or a changed inventoried source. Recreate the container for a fresh run.
- Template counts omit individual condition outcomes and some engine-specific tags.

## Runtime boundaries

The server uses Marko's standard application boot and request handling with an instrumented view engine. Custom front-controller code in `public/index.php` is bypassed. MarkoLens extends Twig's default parser to preserve source positions during compilation. Applications that replace the parser with `Environment::setParser()` are outside the tested configuration.

The Latte adapter observes Marko's `ModuleLoader::resolvePath()` during compilation, collects a separate line map for each `Engine::generate()` call during inventory and isolates instrumented classes through Latte's `generateTemplateHash()`. Subclasses can override `getUniqueId()` while using Marko's standard content resolution. A custom content loader that bypasses that resolution has no verified source path. Check these hooks when upgrading Marko or Latte.

The Twig adapter uses the private parser visitor list. It observes template loads, cache key and source lookups, and compilation. It leaves `setLoader()` untouched. Use a fresh cache for the coverage server. Classes compiled outside MarkoLens lack probes. When upgrading Twig or Marko, run the resolver, loader, embed and retained-wrapper scenarios to verify template identity and request counts.

Twig can return the very same wrapper for different names. If a single chain serves both names through different children with the same cache key, a later direct call to that wrapper carries no name to distinguish them. MarkoLens uses the selection recorded for that template and loader. For a new chain it can reuse a selection from an original or appended loader. If there is no such evidence, as with an unevaluated iterator, it uses the most recent selection for that template. The tests cover synchronous nesting. Interleaved streaming of the same template remains untested.

The project is mounted read-only. Compiled views, hit records and other `storage/` contents live in temporary memory and disappear when the container stops. Applications that need existing files in `storage/` or extra services require additional configuration.

## License

MarkoLens is distributed under the [Elastic License 2.0](LICENSE). Third-party dependencies retain their own licenses.
