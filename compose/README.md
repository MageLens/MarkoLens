<!--
Copyright (c)  MageLens
SPDX-License-Identifier: Elastic-2.0
License: see LICENSE in the repository root.
-->

# Run MarkoLens with Docker Compose

You can copy this directory on its own. Run the following commands from the directory containing `compose.yaml`.

Use Docker Compose v2.24.4 or newer, Bash, curl, OpenSSL and tar. The first checkout ownership check downloads the pinned MageLens Core archive. Later checks verify and reuse the copy in `${XDG_CACHE_HOME:-$HOME/.cache}/magelens/core`. Help works offline without an installation.

## Run the demo

The demo also needs Git. From this directory, choose a command.

| Template engine | Cypress | Playwright |
| --- | --- | --- |
| Twig (default) | `./install.sh --demo` | `./install.sh --playwright --demo` |
| Latte | `./install.sh --latte --demo` | `./install.sh --playwright --latte --demo` |

The installer fetches the [pinned sample tests](demo/samples.commit), installs Marko Admin Panel 0.18.0 and runs four tests in Chrome for Testing. It uses a temporary application and SQLite database, even if `MARKO_APP` points to your project. The containers and database are removed after the run.

Both runners use the [pinned Chrome for Testing](demo/chrome.sh). The first Cypress build compiles the patched runner from source. Each Cypress run checks eleven browser regressions and writes the results and build details to `coverage/cypress-runner-results.json`.

Open `coverage/index.html`. Follow a sign-in through `LoginController.php`, the dashboard template and the sample widget in `public/drafts.js`. The filter runs twice. The message for an empty result stays uncovered.

Run `./bin/run-coverage` to repeat the selected demo with your local tests and a fresh database. Use `--runner=cypress` or `--runner=playwright` to check the installed runner. A mismatch stops before Docker starts. To change runners, rerun the installer with the desired demo flags. Move any edited suite in `.runtime/<commit>/Test/` aside before reinstalling.

## Switch targets

The last successful installation selects the target in `.runtime/install-profile`. Installing your application replaces the demo selection. An explicit `./install.sh --demo` selects the demo again, even with `MARKO_APP` exported. Save a copy of `coverage/` before switching if you want to compare reports.

Run one installation, coverage run or export at a time per checkout. They share a selection even when you change `COMPOSE_PROJECT_NAME`. A competing command exits with status 1. Wait for the active command to finish and retry. If an interruption leaves `.runtime/workflow.lock` behind, check that no command or Docker operation is still active in this checkout before running `rmdir .runtime/workflow.lock`.

A failed installation keeps the previous selection. Once Compose starts replacing the web container, the same URL can serve a different application. If installation fails at that point, `./bin/run-coverage` and `./bin/report` block that project's session until you successfully rerun `./install.sh` with the intended application and Compose project.

After upgrading, rerun the installer with the intended application or demo to save the new profile. To repair a damaged demo runner, repeat the same demo selection with an explicit `--cypress` or `--playwright`. If the previous target cannot be verified, restore this checkout's verified profile backup before reinstalling.

An empty demo suite exits 3 before web startup and keeps the last report. Use `./bin/run-coverage --help` for options at any time. Demos start services automatically. To restart an application server, use `./install.sh`.

## Start the coverage server

Use a disposable local test application with dependencies already installed. The project needs its standard `public/`, `storage/` and `vendor/` directories. Use test credentials and services. Application code runs normally and can still write to external databases.

```sh
export MARKO_APP=/absolute/path/to/your/marko-project
./install.sh
```

The installer resolves `MARKO_APP` to a physical directory before building. If you use a symlink such as `current`, switching it leaves the server on the original release. Use the printed export command to collect that release’s coverage before reinstalling for the new release.

Point your browser tests at the printed URL. For a fixed port, set `MARKOLENS_PORT` before starting. Set `COMPOSE_PROJECT_NAME` to run a separate Compose project. The installer saves the name Compose resolves, including defaults from `.env` or the checkout directory.

Two directories named `compose` usually have the same default project name. Before installation, displaying the application URL or exporting coverage, MarkoLens checks the physical checkout path of the project's running and stopped containers. If a different checkout owns them, run the command there or install the second copy with a distinct `COMPOSE_PROJECT_NAME` and an available port.

For an application, `./bin/run-coverage` prints the selected project, its last installed URL and export instructions. It exits with status 1 because there is no managed suite. It leaves services and reports untouched. Coverage accumulates across requests for the lifetime of the server. MarkoLens cannot determine whether your external tests passed.

After the tests finish, export the results before stopping the container. `./bin/report` restores the saved application and Compose project and rejects conflicting shell overrides. In another shell, use the printed export command with both variables. Keep the same variables set for `docker compose down`.

```sh
./bin/report
docker compose down
```

Open `coverage/index.html` or read `coverage/coverage-summary.json`. Keep the `combined/` directory alongside `index.html`. It holds the stylesheet, offline directory browser and source pages. To select a different output directory, run `./bin/report path/to/output`. The HTML includes the original PHP, JavaScript and template sources. Keep it private if your source is private.

Each successful export replaces `index.html`, `coverage-summary.json` and the entire `combined/` directory. Keep your own files outside `combined/`. If validation or rendering fails, the previous report stays in place.

## PHP and JavaScript coverage

PHP coverage includes `.php` files in `app/` and `modules/`. To add Composer packages, export a comma-separated list of package names before starting the server. For example, use `export MARKOLENS_VENDOR_ROOTS=marko/admin-panel,marko/admin-auth`. A missing package stops startup. The demo sets its own scope.

Alternatively, set `vendorRoots` in the application’s `coverage.config.json` to paths such as `["vendor/marko/admin-panel", "vendor/marko/admin-auth"]`. Choose either this setting or `MARKOLENS_VENDOR_ROOTS`. The same file accepts `javascript.libraries`, `javascript.exclude` entries with a `path` and `reason`, and `javascript.requiredExecuted`. Use application-relative paths such as `public/cart.js`. Required scripts must execute a statement before export. Reinstall after changing scope to recreate the server.

Public `.js` and `.mjs` files are measured automatically. Inline scripts, TypeScript and remote scripts are outside this scope. Allow same-origin requests to `/__markolens/javascript` and wait for application activity to finish before exporting. A blocked or interrupted upload can leave hits missing.

## Reading the report

Choose a language for its file tree, or search all sources together. The JavaScript headline counts statements. The directory totals count distinct executable lines. A single line can contain several statements. Open the source page for function counts and branch alternatives.

List bundled scripts in `javascript.libraries`, for example `["public/vendor.js"]`. All other included scripts count as application code. Under **Coverage by language**, open **Application JavaScript** or **Bundled JavaScript libraries** to see each nonempty group. Both use the same source pages as the combined view.

For compatibility, the top-level `files` and `totals` in `coverage-summary.json` still describe templates. `php.files` and `php.totals` count PHP lines. `javascript.totals` counts statements across both groups. Each entry under `javascript.files` contains its `group`, source line hits, metric totals and counters with their original locations. `javascript.groups` contains Istanbul summaries for `all`, `application` and `libraries`. MarkoLens keeps the group pages under `combined/` and the summaries in the existing JSON file so a single export replaces them together.

A zero marks an executable line the tests missed. A blank hit count means the line was outside measurement. If a source file changes during the run, export stops and preserves your previous report. Restart with `./install.sh` to measure the new source.

See the [coverage reference](coverage-reference.md) for collection details and examples of [how template lines are counted](coverage-reference.md#template-counts).

## Tested configuration

Marko 0.18.0 on PHP 8.6.0 with one standard view driver at a time, Twig 3.31.1 or Latte 3.1.11. To supply additional extensions, set `PHP_IMAGE` to a compatible PHP 8.6 CLI base with the official image's PHP build tools and Node runtime dependencies.

## Runtime boundaries

The web container mounts the project read-only. Compiled views and hit records use temporary storage. The server boots Marko directly, bypassing custom code in `public/index.php`. See [runtime details](coverage-reference.md#runtime-boundaries) for custom template engines and loaders.

## Known limitations

These specialized Latte configurations are tracked separately.

- **Non-cloneable engines** [#3](https://github.com/MageLens/MarkoLens/issues/3). A private or protected `__clone()` prevents inventory from copying the configured engine and stops startup. The standard cloneable Latte engine works.
- **Preprocessing in `ModuleLoader::getContent()`** [#4](https://github.com/MageLens/MarkoLens/issues/4). Inventory uses the standard module loader. If preprocessing shifts executable lines, requests can return HTTP 200 while export fails with `Unexpected template hit`. For a static change such as adding a leading line, save the transformed template on disk and use the standard loader. No workaround was verified for request-dependent transformations.

## License

MarkoLens is distributed under the [Elastic License 2.0](LICENSE). Third-party dependencies retain their own licenses.
