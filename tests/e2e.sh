#!/usr/bin/env bash
# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

set -euo pipefail
cd "$(dirname "$0")/.."

work=$(mktemp -d)
export COMPOSE_PROJECT_NAME="markolens-e2e-$$"
export MARKO_APP="$work/app" MARKOLENS_PORT=0
export MARKOLENS_UID MARKOLENS_GID
MARKOLENS_UID=$(id -u)
MARKOLENS_GID=$(id -g)
compose=(docker compose -f "$work/compose/compose.yaml")
cleanup() {
    "${compose[@]}" --profile report down --volumes --rmi local || true
    rm -rf "$work"
}
trap cleanup EXIT

# Build from a standalone copy before even creating the fixture application.
mkdir "$work/compose"
tar -C compose --exclude=.env --exclude=.runtime --exclude=coverage --exclude=node_modules -cf - . | tar -C "$work/compose" -xf -
"${compose[@]}" --profile report config --format json | node -e '
    const config = JSON.parse(require("node:fs").readFileSync(0));
    const assert = require("node:assert/strict");
    assert.equal(config.services.web.build.context, process.argv[1]);
    assert.equal(config.services.report.build.context, process.argv[1] + "/report");
    assert.equal(config.services.report.network_mode, "none");
' "$work/compose"
"${compose[@]}" build web report
if [[ $(uname -s) == Linux ]]; then
    source compose/demo/chrome.sh
    docker build --target core --output "type=local,dest=$work/core" compose/report
    bash "$work/core/browser-runner/install-chrome.sh" "$work/chrome"
    export CHROME_FOR_TESTING="$work/chrome/chrome"
fi
mkdir "$work/report"
echo 'Keep this file' > "$work/report/notes.txt"

for scenario in twig latte html.twig html.latte transient.twig factory.twig factory.latte restored.twig restored.latte retained.twig \
    email-lines.twig email-same.twig repository.twig marko-first.twig filesystem-first.twig \
    embed.twig nested-embed.twig inline-marko-first.twig inline-filesystem-first.twig inline-before.twig inline-after.twig \
    block-marko.twig block-filesystem.twig macro-marko.twig macro-filesystem.twig macro-owner.twig \
    wrapper-filesystem.twig wrapper-marko.twig coalesce.twig \
    import-call.twig import-only.twig import-twice.twig import-last.twig \
    chain-array.twig chain-iterator.twig chain-generator.twig \
    saved-marko.twig saved-filesystem.twig macro-list-marko.twig macro-list-filesystem.twig \
    macro-from-marko.twig macro-from-filesystem.twig include-argument.twig include-expressions.twig \
    email-lines.latte email-same.latte repository.latte macro-block-marko.twig macro-block-filesystem.twig \
    macro-inline-marko.twig macro-inline-filesystem.twig \
    cache-id.latte clone.latte clone-both.latte boot.latte \
    cache-page.latte cache-email.latte cache-same.latte cache-file.latte \
    inventory.latte nested.latte override.latte directives.latte; do
    extension=$scenario
    engine=${extension##*.}
    queries=('' '?email=1')
    mkdir -p "$MARKO_APP/storage"
    cp -R tests/fixture "$work/fixture"
    mkdir "$work/fixture/config"
    views="$work/fixture/app/catalog/resources/views"
    if [[ $scenario == cache-*.latte || $scenario == clone*.latte || $scenario == boot.latte ]]; then
        extension=latte
        echo "<?php return ['latte_case' => '$scenario'];" > "$work/fixture/config/catalog.php"
        printf '\nEmail {$label}\n' > "$views/partial.email.latte"
        case "$scenario" in
            cache-page.latte) queries=('' '?mail=1' '?cached=1' '?mail=1&cached=1') ;;
            cache-email.latte) queries=('?mail=1' '' '?mail=1&cached=1' '?cached=1') ;;
            cache-same.latte)
                cp "$views/partial.latte" "$views/partial.email.latte"
                queries=('' '?mail=1' '?cached=1' '?mail=1&cached=1')
                queries+=('?reverse=1&mail=1' '?reverse=1' '?reverse=1&mail=1&cached=1' '?reverse=1&cached=1')
                ;;
            cache-file.latte) queries=('' '?cached=1' '?disabled=1' '?disabled=1&cached=1') ;;
            cache-id.latte) queries=('?id=prefix' '?id=prefix&cached=1' '?id=suffix' '?id=suffix&cached=1' '?id=opaque' '?id=opaque&cached=1') ;;
            boot.latte) queries=('' '?cached=1' '?clone=1' '?clone=1&cached=1' '?prebuilt=1' '?prebuilt=1&cached=1') ;;
            *) queries=('' '?cached=1' '?alternate=1' '?alternate=1&cached=1' '?files=1' '?files=1&cached=1') ;;
        esac
    elif [[ $scenario == override.latte ]]; then
        extension=latte
        queries=('' '?cached=1')
        echo "<?php return ['override_compile' => true];" > "$work/fixture/config/catalog.php"
    elif [[ $scenario == inventory.latte || $scenario == nested.latte ]]; then
        extension=latte
        echo "<?php return ['restore_loader' => true, 'compile_case' => '$scenario'];" > "$work/fixture/config/catalog.php"
        if [[ $scenario == inventory.latte ]]; then
            sed -i 's/{$title}/{catalogTitle($title)|catalogLabel}/' "$views/index.latte"
        fi
    elif [[ $scenario == directives.latte ]]; then
        extension=latte
        cat > "$views/partial.latte" <<'LATTE'
{var $i = 0}
{while $i++ < 2}
<div n:attr="title => $label">
    <span n:class="$label">Hello</span>
</div>
{/while}
{while false}
<b n:attr="title => $missing">{$missing}</b>
{/while}
{while}
<i n:attr="title => null" n:class="false">{$label}</i>
{/while false}
{foreach [1, 2, 3] as $value}
{iterateWhile true}
<em>{$value}</em>
{/iterateWhile}
{/foreach}
{foreach [1, 2, 3] as $value}
{iterateWhile}
<em>{$value}</em>
{/iterateWhile true}
{/foreach}
{if false}
<b n:class="$missing">Skipped</b>
{/if}
<strong n:while="$i++ < 5" n:attr="title => false ? $missing : 'A & B'">{$label}</strong>
LATTE
    elif [[ $scenario == include-* ]]; then
        extension=twig
        queries=('' '?cached=1')
        echo "<?php return ['macros' => true];" > "$work/fixture/config/catalog.php"
        echo '{{ shop }}' > "$views/details.twig"
        cat > "$views/index.twig" <<'TWIG'
{% macro card(s) %}
<small>{{ s }}</small>
{% endmacro %}
{{ _self.card(
    include('catalog::details')
) ?? 'unknown' }}
TWIG
        if [[ $scenario == include-expressions.twig ]]; then
            cat >> "$views/index.twig" <<'TWIG'
{{ _self.card(_self.card(
    include('catalog::details')
)) ?? 'unknown' }}
{{ [
    include('catalog::details')
][0] ?? 'unknown' }}
{{
    include('catalog::details') ?? 'unknown' }}
{{ _self.card(
    include('catalog::details')
) }}
{{ _self.card(
    include('catalog::details')
) ?: 'unknown' }}
{{ _self.card(
    include('catalog::details')
) | default('unknown') }}
{{ _self.card(
    (include)('catalog::details')
) ?? 'unknown' }}
{{ shop ? 'skipped' :
    include('catalog::details') }}
TWIG
        fi
    elif [[ $scenario == coalesce.twig || $scenario == import-* ]]; then
        extension=twig
        echo "<?php return ['macros' => true];" > "$work/fixture/config/catalog.php"
        if [[ $scenario == coalesce.twig ]]; then
            queries=('' '?cached=1')
            cat > "$views/index.twig" <<'TWIG'
{% import 'catalog::details' as ui %}
{{ ui.card(shop) ?? 'unknown' }}
{% from 'catalog::details' import badge as tag %}
{{ tag(shop) ?? 'unknown' }}
{% macro local(s) %}{{ s }}{% endmacro %}
{{ _self.local(shop) ?? 'unknown' }}
{{ ui.label(shop) }}
{{ ui.label(_self.local(shop)) }}
{{ ui.standard(shop)|default('unknown') }}
{{ ui.choice(shop) ?: 'unknown' }}
{{ ui.unused is defined ? 'defined' : 'missing' }}
{{ ui.missing(shop) ?? 'fallback' }}
TWIG
            cat > "$views/details.twig" <<'TWIG'
{% macro card(s) %}<small>{{ s }}</small>{% endmacro %}
{% macro badge(s) %}<b>{{ s }}</b>{% endmacro %}
{% macro label(s) %}{{ s }}{% endmacro %}
{% macro standard(s) %}{{ s }}{% endmacro %}
{% macro choice(s) %}{{ s }}{% endmacro %}
{% macro unused(s) %}{{ s }}{% endmacro %}
TWIG
        else
            queries=('?invalidate=1' '?invalidate=1&cached=1' '' '?cached=1')
            cat > "$views/details.twig" <<'TWIG'
{% macro card(s) %}
<small>{{ s }}</small>
{% endmacro %}
{{ shop }}
TWIG
            {
                if [[ $scenario == import-last.twig ]]; then echo "{% include 'catalog::details' %}"; fi
                echo "{% import 'catalog::details' as ui %}"
                if [[ $scenario != import-only.twig ]]; then echo '{{ ui.card(shop) }}'; fi
                if [[ $scenario == import-twice.twig ]]; then
                    echo "{% import 'catalog::details' as other %}"
                    echo '{{ other.card(shop) }}'
                fi
                if [[ $scenario != import-last.twig ]]; then echo "{% include 'catalog::details' %}"; fi
            } > "$views/index.twig"
        fi
    elif [[ $scenario == saved-* ]]; then
        extension=twig
        echo "<?php return ['restore_loader' => true, 'retain_footer' => true, 'chain' => 'plain', 'saved_import' => '$scenario'];" > "$work/fixture/config/catalog.php"
        queries=('' '?cached=1' '?from=1' '?from=1&cached=1'
            '?chain=explicit' '?chain=explicit&cached=1' '?chain=explicit&from=1' '?chain=explicit&from=1&cached=1')
        cat > "$views/footer.twig" <<'TWIG'
{% macro badge(s) %}
<small>{{ s }}</small>
{% endmacro %}
<footer>{{ shop }}</footer>
TWIG
        cat > "$views/index.twig" <<'TWIG'
{% if use_from %}
{% from footer import badge %}
{{ badge(shop) }}
{% include footer %}
{% else %}
{% import footer as ui %}
{{ ui.badge(shop) }}
<footer>Market</footer>
{% endif %}
TWIG
    elif [[ $scenario == chain-* ]]; then
        extension=twig
        echo "<?php return ['restore_loader' => true, 'retain_footer' => true, 'chain' => '$scenario'];" > "$work/fixture/config/catalog.php"
        if [[ $scenario == chain-generator.twig ]]; then
            for mode in explicit nested appended; do
                queries+=("?chain=$mode" "?chain=$mode&cached=1")
            done
        fi
    elif [[ $scenario == block-* || $scenario == macro-* ]]; then
        extension=twig
        queries=('' '?cached=1' '?distinct=1' '?distinct=1&cached=1' '?error=1' '?again=1')
        echo "<?php return ['dispatch' => '$scenario'];" > "$work/fixture/config/catalog.php"
        if [[ $scenario == block-* ]]; then
            cat > "$views/index.twig" <<'TWIG'
{% if not available %}
{% block detail %}
<small>{{ shop }}</small>
{% endblock %}
{% endif %}
{{ preview_block('detail') }}
<h1>{{ title }}</h1>
TWIG
        elif [[ $scenario == macro-block-* ]]; then
            # A bare name equal to the compiled template's name takes Twig's
            # self shortcut. A list always asks the environment for the owner.
            cat > "$views/index.twig" <<'TWIG'
{% macro card(shop, outer) %}
{% set other = block('external', [outer]) %}
{{ block('panel') }}
{% endmacro %}
{% if not available %}
{% block external %}{{ outer }}{% endblock %}
{% block panel %}{{ block('detail') }}{% endblock %}
{% block detail %}{% block label %}<small>{{ shop }}</small>{% endblock %}{% endblock %}
{% endif %}
{% import inner as preview %}
{{ preview.card(shop, outer) }}
<h1>{{ title }}</h1>
TWIG
        elif [[ $scenario == macro-inline-* ]]; then
            queries+=('?named=1&warm=1' '?named=1&warm=1&cached=1')
            cat > "$views/index.twig" <<'TWIG'
{% macro card(shop) %}<small>{{ shop }}</small>{% endmacro %}
{% macro heading(title) %}<h1>{{ title }}</h1>{% endmacro %}
{{ title }}
TWIG
        else
            import="'index.twig'"
            if [[ $scenario == macro-filesystem.twig ]]; then import="'catalog::index'"; fi
            if [[ $scenario == macro-list-* || $scenario == macro-from-* ]]; then
                import=candidates
                queries+=('?single=1' '?single=1&cached=1' '?string=1' '?missing=1')
            fi
            binding="import $import as preview"
            call=preview.card
            if [[ $scenario == macro-from-* ]]; then
                binding="from $import import card"
                call=card
            fi
            cat > "$views/index.twig" <<TWIG
{% macro card(shop) %}
<small>{{ shop }}</small>
{% endmacro %}
{% $binding %}
{{ $call(shop) }}
<h1>{{ title }}</h1>
TWIG
            if [[ $scenario == macro-owner.twig ]]; then
                cat >> "$views/index.twig" <<'TWIG'
{% block owner %}{% import _self as preview %}{{ preview.label(title) }}{% endblock %}
{% macro label(title) %}{{ title }}{% endmacro %}
{{ _self.label(title) }}
{% block repeat %}{{ preview.card(_self.label(shop)) }}{% endblock %}
TWIG
            fi
        fi
    elif [[ $scenario == wrapper-* ]]; then
        extension=twig
        echo "<?php return ['restore_loader' => true, 'wrapper' => '$scenario'];" > "$work/fixture/config/catalog.php"
        queries+=('?chain=theme' '?chain=nested&direct=1' '?chain=before' '?chain=override&direct=1'
            '?chain=temporary&direct=1' '?chain=appended&direct=1' '?chain=plain')
        sed "s/include('catalog::footer')/include(footer)/" tests/fixture/app/catalog/resources/views/index.twig > "$views/index.twig"
    elif [[ $scenario == *embed.twig ]]; then
        extension=twig
        queries=('' '?sold=1')
        echo "<?php return ['embeds' => true];" > "$work/fixture/config/catalog.php"
        echo '{% block detail %}{{ notice }}{% endblock %}' > "$views/details.twig"
        cat > "$views/index.twig" <<'TWIG'
{% embed 'catalog::details' %}
{% block detail %}
{% if available %}
{{ title }}
{% else %}
{{ notice }}
{% endif %}
{% endblock %}
{% endembed %}
TWIG
        if [[ $scenario == nested-embed.twig ]]; then
            cat >> "$views/index.twig" <<'TWIG'
{% block panel %}
{% embed 'catalog::details' %}
{% block detail %}
{% embed 'catalog::details' %}
{% block detail %}
{{ title }}
{% endblock %}
{% endembed %}
{{ notice }}
{% endblock %}
{% endembed %}
{% endblock %}
TWIG
        fi
    elif [[ $scenario == inline-before.twig || $scenario == inline-after.twig ]]; then
        extension=twig
        echo "<?php return ['restore_loader' => true, 'inline_order' => '$scenario'];" > "$work/fixture/config/catalog.php"
        queries+=('?error=1')
    elif [[ $scenario == email-* || $scenario == repository.* ]]; then
        extension=$engine
        echo "<?php return ['alternate' => '$scenario'];" > "$work/fixture/config/catalog.php"
        queries+=('?ordinary=1')
        if [[ $scenario == email-lines.twig ]]; then
            echo 'Email {{ notice }}' > "$views/unused.email.twig"
        elif [[ $scenario == email-same.twig ]]; then
            printf '\n\n\n\n\nEmail {{ notice }}\n' > "$views/unused.email.twig"
        elif [[ $scenario == email-lines.latte ]]; then
            echo 'Email {$notice}' > "$views/unused.email.latte"
        elif [[ $scenario == email-same.latte ]]; then
            queries+=('?retained=1')
            printf '\n\n\n\n\nEmail {$notice}\n' > "$views/unused.email.latte"
        fi
    elif [[ $scenario == *-first.twig ]]; then
        extension=twig
        echo "<?php return ['restore_loader' => true, 'identity' => '$scenario'];" > "$work/fixture/config/catalog.php"
        if [[ $scenario == inline-* ]]; then
            sed 's|<footer>{{ shop }}|<footer data-source="{{ _self }}">{{ include(template_from_string("{{ shop }}")) }}|' \
                tests/fixture/app/catalog/resources/views/footer.twig > "$views/footer.twig"
        else
            sed 's/<footer>/<footer data-source="{{ _self }}">/' tests/fixture/app/catalog/resources/views/footer.twig > "$views/footer.twig"
        fi
        echo '<pre id="preview">{{ identity }}</pre>' >> "$views/index.twig"
    elif [[ $extension == twig ]]; then
        echo "<?php return ['shared_engine' => true];" > "$work/fixture/config/catalog.php"
        # A file earlier in the chain shadows the unrendered Marko template.
        echo 'News from {{ notice }}' > "$work/fixture/email/catalog::unused"
    elif [[ $extension == html.* ]]; then
        echo "<?php return ['shared_view' => true];" > "$work/fixture/config/catalog.php"
    elif [[ $extension == factory.* ]]; then
        echo "<?php return ['view_factory' => true];" > "$work/fixture/config/catalog.php"
    elif [[ $extension == retained.twig ]]; then
        echo "<?php return ['restore_loader' => true, 'retain_footer' => true];" > "$work/fixture/config/catalog.php"
        queries+=('?direct=1')
    elif [[ $extension == restored.* ]]; then
        echo "<?php return ['restore_loader' => true];" > "$work/fixture/config/catalog.php"
        if [[ $extension == restored.twig ]]; then
            mkdir "$work/fixture/theme"
            echo 'Theme {{ notice }}' > "$work/fixture/theme/catalog::unused"
            queries+=('?theme=1' '?debug=1' '?loose=1' '?theme=1&debug=1')
            queries+=('?late=1' '?invalidate=1' '?late=1&invalidate=1&theme=1')
            queries+=('?switch=theme' '?switch=missing' '?switch=theme' '?switch=missing')
        fi
    fi
    if [[ $extension != "$engine" ]]; then
        printf "<?php return ['extension' => '.%s'];\n" "$extension" > "$work/fixture/config/view.php"
        for file in "$work/fixture"/{app/catalog,modules/original/catalog}/resources/views/*."$engine"; do
            mv "$file" "${file%.*}.$extension"
        done
    fi
    if [[ $extension == html.twig ]]; then
        echo '{{ catalogMessage is visible ? preview_message(catalogMessage)|preview_label }}' > "$work/fixture/app/catalog/resources/views/partial.html.twig"
    elif [[ $extension == retained.twig || $scenario == chain-* || $scenario == inline-before.twig || $scenario == inline-after.twig ]]; then
        # Keep the output and include probes on separate lines, as in the original.
        sed -e "s/{% set content = include('catalog::footer') %}/{{/" -e 's/{{ content }}/    include(footer) }}/' \
            tests/fixture/app/catalog/resources/views/index.twig > "$work/fixture/app/catalog/resources/views/index.$extension"
    fi
    if [[ $scenario == twig ]]; then
        echo '<?php function neverCalled(): int { return 12; }' > "$work/fixture/app/catalog/Archive.php"
        cat > "$work/fixture/public/hoist.js" <<'JS'
window.hoistedCalls = 0;
function fetch(...args) {
    window.hoistedCalls++;
    return window.browserFetch(...args);
}
JS
        # A module can shadow browser globals and wrap both fetch and JSON.stringify.
        # Cap recursion so a broken observer fails the test without hanging Chromium.
        cat > "$work/fixture/public/wrapper.js" <<'JS'
export const crypto = null;
export const original = window.fetch;
window.fetchCalls = 0;
window.fetch = (...args) => {
    if (++window.fetchCalls === 5) {
        window.fetch = original;
    }
    return original(...args);
};
const stringify = JSON.stringify;
window.stringifyCalls = 0;
JSON.stringify = (...args) => {
    if (++window.stringifyCalls === 5) {
        JSON.stringify = stringify;
    }
    return stringify(...args);
};
JS
        echo 'window.addFee = function (cost, cost) { return cost + 1; };' > "$work/fixture/public/fee.js"
        echo 'window.offline = true;' > "$work/fixture/public/offline.mjs"
        echo 'window.fail = true;' > "$work/fixture/public/ignored.spec.js"
    fi
    cp -R "$work/fixture/." "$MARKO_APP/"
    cp tests/"$engine"/composer.{json,lock} "$MARKO_APP/"
    composer install --working-dir="$MARKO_APP" --no-interaction --no-plugins --no-scripts --no-progress
    if [[ $scenario == twig ]]; then bash tests/application-session.sh "$work"; fi

    # Recreating the service gives the measured run a fresh storage volume.
    "${compose[@]}" -f tests/baseline.yaml up --no-build -d --force-recreate --wait --wait-timeout 60
    plain="http://$("${compose[@]}" port web 8080)/"
    for offset in "${!queries[@]}"; do
        query=${queries[$offset]}
        if ! status=$(curl -fsS -o "$work/$offset.html" -w '%{http_code}' "$plain$query") || [[ $status != 200 ]]; then
            "${compose[@]}" logs
            exit 1
        fi
        if [[ $scenario == cache-page.latte || $scenario == cache-email.latte ]]; then
            if ((offset >= 2)); then cmp "$work/$((offset - 2)).html" "$work/$offset.html"; fi
        elif [[ $offset != 0 && $scenario != *embed.twig ]]; then
            cmp "$work/0.html" "$work/$offset.html"
        fi
    done
    if [[ $scenario == inline-before.twig ]]; then
        cp "$work/0.html" "$work/inline-before.html"
    elif [[ $scenario == inline-after.twig ]]; then
        cmp "$work/inline-before.html" "$work/0.html"
    fi

    if ! "${compose[@]}" up -d --force-recreate --timeout 1 --wait --wait-timeout 60; then
        "${compose[@]}" logs
        exit 1
    fi
    if [[ $scenario == twig ]]; then
        "${compose[@]}" exec -T web php < tests/php-coverage.php
    elif [[ $scenario == override.latte ]]; then
        "${compose[@]}" exec -T web php < tests/latte/compile.php
    fi

    report="$work/compose/bin/report"
    if "$report" "$work/report" >"$work/log" 2>&1; then
        echo 'A fresh server must not report coverage before a visit' >&2
        exit 1
    fi
    grep -F 'No HTTP requests recorded' "$work/log"

    url="http://$("${compose[@]}" port web 8080)"
    if ! node tests/scenario.mjs "$scenario" "$extension" "$url" "$work/report" "$report" "$work" "${queries[@]}"; then
        "${compose[@]}" logs
        exit 1
    fi
    grep -Fxq 'Keep this file' "$work/report/notes.txt"
    diff -ru "$work/fixture/app" "$MARKO_APP/app"
    diff -ru "$work/fixture/modules" "$MARKO_APP/modules"

    cp -R "$work/report" "$work/saved"
    if [[ $scenario == twig ]]; then
        for path in app/catalog/Archive.php public/fee.js; do
            echo 'Changed' >> "$MARKO_APP/$path"
            if "$report" "$work/report" >"$work/log" 2>&1; then
                echo "Accepted hits against a changed file $path" >&2
                exit 1
            fi
            grep -F "$path" "$work/log"
            diff -ru "$work/saved" "$work/report"
            cp "$work/fixture/$path" "$MARKO_APP/$path"
        done
        # A corrupt observation on disk must not replace the last complete report.
        snapshots=storage/markolens/snapshots.jsonl
        "${compose[@]}" exec -T web node -e '
            const fs = require("node:fs");
            const file = process.argv[1];
            fs.copyFileSync(file, file + ".saved");
            const row = JSON.parse(fs.readFileSync(file, "utf8").split("\n", 1)[0]);
            row[1] += "\n";
            fs.appendFileSync(file, JSON.stringify(row) + "\n");
        ' "$snapshots"
        if "$report" "$work/report" >"$work/log" 2>&1; then
            echo 'Accepted a corrupt JavaScript observation ID' >&2
            exit 1
        fi
        grep -F 'Unexpected JavaScript snapshot' "$work/log"
        diff -ru "$work/saved" "$work/report"
        "${compose[@]}" exec -T web mv "$snapshots.saved" "$snapshots"

        # Reject a stale map even when the number of counters is unchanged.
        "${compose[@]}" exec -T -e NODE_PATH=/opt/node_modules web node -e '
            const fs = require("node:fs");
            const file = "storage/markolens/istanbul.json";
            fs.copyFileSync(file, file + ".saved");
            const scripts = require("@magelens/core/shared-coverage/v1/data").readJson(file);
            scripts["public/fee.js"].statementMap[0].start.line++;
            fs.writeFileSync(file, JSON.stringify(scripts));'
        if "$report" "$work/report" >"$work/log" 2>&1; then
            echo 'Accepted a changed JavaScript baseline' >&2
            exit 1
        fi
        grep -F 'JavaScript baseline changed during coverage' "$work/log"
        diff -ru "$work/saved" "$work/report"
        "${compose[@]}" exec -T web mv storage/markolens/istanbul.json.saved storage/markolens/istanbul.json
    fi
    echo 'Changed' >> "$MARKO_APP/app/catalog/resources/views/index.$extension"
    if "$report" "$work/report" >"$work/log" 2>&1; then
        echo 'Accepted hits against a changed template' >&2
        exit 1
    fi
    grep -F 'Template changed during coverage' "$work/log"
    diff -ru "$work/saved" "$work/report"
    if [[ $scenario == twig ]]; then
        cp "$views/index.twig" "$MARKO_APP/app/catalog/resources/views/index.twig"
        path=app/catalog/src/Controller/CatalogController.php
        sed -i '/^        $config = /c\        return Response::html("changed");' "$MARKO_APP/$path"
        curl -fsS "$url/" | grep -Fx changed
        cp "$work/fixture/$path" "$MARKO_APP/$path"
        curl -fsS "$url/" | cmp "$work/0.html" -
        if "$report" "$work/report" >"$work/log" 2>&1; then
            echo 'Accepted hits from a modified and restored PHP controller' >&2
            exit 1
        fi
        grep -F "PHP changed during coverage: $path" "$work/log"
        diff -ru "$work/saved" "$work/report"

        # The unused trace viewer's Istanbul maps exceed PHP's 128 MB limit when decoded.
        cp -R node_modules/playwright-core/lib/vite/traceViewer "$MARKO_APP/public/"
        # 17,000 idle counters make each snapshot about 34 KB. The microtask triggers
        # a second snapshot while the initial upload still holds the keepalive budget.
        node -e '
            console.log("queueMicrotask(() => {\n    window.ready = true;\n});");
            console.log("function idle() {" + ("{" + "void 0;".repeat(100) + "}").repeat(170) + "}");
        ' > "$MARKO_APP/public/burst.js"
        "${compose[@]}" up -d --force-recreate --timeout 1 --wait --wait-timeout 60
        node tests/bundles.mjs "http://$("${compose[@]}" port web 8080)" "$report" "$work/bundles"
    fi
    "${compose[@]}" down --volumes --timeout 1
    # Export into the same directory next time. Latte has fewer files than Twig.
    rm -rf "$MARKO_APP" "$work/saved" "$work/fixture"
done
