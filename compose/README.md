# Measure Marko template coverage

Use a disposable local test application with dependencies already installed. This version targets Marko 0.18 on PHP 8.6 with either `marko/view-twig` or `marko/view-latte`. The project needs its standard `public/`, `storage/` and `vendor/` directories. Use test credentials and services. Application code runs normally and can still write to external databases.

From the directory containing `compose.yaml`, set the absolute application path and start the server.

```sh
export MARKO_APP=/absolute/path/to/your/marko-project
export MARKOLENS_UID="$(id -u)" MARKOLENS_GID="$(id -g)"
export COMPOSE_PROJECT_NAME=markolens
docker compose up --build --force-recreate --wait
echo "http://$(docker compose port web 8080)"
```

Point your browser tests at the printed loopback URL. For a fixed port, set `MARKOLENS_PORT` before starting. The default image uses the pinned official PHP 8.6 CLI image. To supply additional extensions, set `PHP_IMAGE` to a compatible PHP 8.6 CLI base before building.

MarkoLens detects the installed Marko view module independently of `view.extension`, so a suffix such as `.html.twig` needs no extra setup. Docker installs the locked [TwigCodeCoverage](https://github.com/MageLens/TwigCodeCoverage) dependency in a separate build stage. Only its parser source enters the runtime image.

MarkoLens leaves engine lifetimes under Marko's control. It recognizes Twig and Latte engines by type, including services registered under custom names. It also checks the engines held by standard Marko views, including views created by application factories. Separate engines keep their own state and contribute hits to the same report.

Inventory resolves the application's view after boot and uses its engine so that filters registered by the view factory are available. Twig templates have separate cache keys for coverage, including templates loaded during boot. The runtime defers parser setup so controllers can register globals before the first render.

After the tests finish, export the results before stopping the container.

```sh
./bin/report
docker compose down
```

Open `coverage/index.html` or read `coverage/coverage-summary.json`. To select a different output directory, run `./bin/report path/to/output`. The HTML includes template source. Keep it private if your source is private.

## Reading the report

- Green lines executed at least once. Red lines had zero hits. Blank counts indicate unmeasured lines, including static markup.
- The collector measures output expressions, dynamic attributes, `if` and `elseif` evaluations, loops and template includes. A false condition counts when evaluated. A condition skipped because an earlier branch matched gets no hit. Counts add up across all probes on a line and all requests since startup. Totals count distinct source lines.
- Twig counts a multiline tag on its opening `{%` line and an output expression on its opening `{{` line. This includes constant expressions inside a `set` capture. An `apply` block counts the expressions in its body once per execution. Its generated output adds no extra hit.
- Twig calls such as `include('catalog::footer')` and `(include)('catalog::footer')` count on the function name's line, even inside a `set` assignment. Calls skipped by a conditional expression get no hit. A macro declaration named `include` adds no executable line.
- Twig sources without a file path, including named and anonymous `createTemplate()` strings, are omitted. Files rendered or included by those templates still count.
- A short name such as `catalog::footer` and a qualified name such as `original/catalog::footer` can select different files. The report separates their hits when paths differ and combines aliases of the same file.
- The report includes active templates that no request rendered. It rejects a run with no requests or a changed inventoried source. Recreate the container for a fresh run.
- Coverage is server-side. It does not measure browser JavaScript, ordinary PHP, individual condition outcomes or every engine-specific tag.

## Runtime boundaries

The server uses Marko's standard application boot and request handling with an instrumented view engine. Custom front-controller code in `public/index.php` is bypassed. MarkoLens extends Twig's default parser to preserve source positions during compilation. Applications that replace the parser with `Environment::setParser()` are outside the tested configuration.

The project is mounted read-only. Compiled views, hit records and other `storage/` contents live in temporary memory and disappear when the container stops. Applications that need existing files in `storage/` or extra services require additional configuration.
