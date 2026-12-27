#!/usr/bin/env bash
# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# The E2E harness supplies the disposable Compose checkout and installed Twig app.
set -euo pipefail
work=$(mktemp -d "$1/session.XXXXXXXX")
unset COMPOSE_PROJECT_NAME
project="markolens-session-$$"
other="$project-other"
cp -R "$1/compose" "$work/$project"
cd "$work/$project"
cleanup() {
    docker compose -p "$other" --profile report down --timeout 1 --volumes --rmi local || true
    docker compose --profile report down --timeout 1 --volumes --rmi local || true
    # Compose can leave the secondary profile's report image tagged after down.
    if docker image inspect "$other-report:latest" >/dev/null 2>&1; then
        docker image rm "$other-report:latest"
    fi
}
trap cleanup EXIT

second="$work/second app"
cp -R "$MARKO_APP" "$second"
echo '/* second */' > "$second/public/catalog.css"
echo 'window.second = true;' > "$second/public/second.js"

./install.sh
address=$(docker compose port web 8080)
curl -fsS "http://$address/catalog.css" | cmp - "$MARKO_APP/public/catalog.css"

# A second standalone checkout has the same default project and a copy of the
# saved profile. Neither is proof that it owns the running containers.
mkdir "$work/copy"
cp -R "$work/$project" "$work/copy/"
(
    cd "$work/copy/$project"
    if MARKOLENS_PORT="${address##*:}" MARKO_APP="$second" ./install.sh > "$work/session.log" 2>&1; then exit 1; fi
    grep -F 'another checkout' "$work/session.log"
    for command in ./bin/run-coverage ./bin/report; do
        if "$command" > "$work/session.log" 2>&1; then exit 1; fi
        grep -F 'another checkout' "$work/session.log"
        if grep -F "$address" "$work/session.log"; then exit 1; fi
    done
    test ! -e coverage
)
curl -fsS "http://$address/catalog.css" | cmp - "$MARKO_APP/public/catalog.css"
printf 'COMPOSE_PROJECT_NAME=%s\n' "$project" > .env
mkdir "$work/fail-port"
export REAL_DOCKER
REAL_DOCKER=$(command -v docker)
cat > "$work/fail-port/docker" <<'STUB'
#!/usr/bin/env bash
if [[ $* == 'compose port web 8080' ]]; then exit 1; fi
exec "$REAL_DOCKER" "$@"
STUB
chmod +x "$work/fail-port/docker"

# Reuse the same port and fail only after Compose has actually replaced A with B.
if PATH="$work/fail-port:$PATH" MARKOLENS_PORT="${address##*:}" MARKO_APP="$second" ./install.sh; then
    echo 'Installation unexpectedly succeeded without a port lookup' >&2
    exit 1
fi
curl -fsS "http://$address/catalog.css" | cmp - "$second/public/catalog.css"
curl -fsS "http://$address/" > /dev/null
for command in ./bin/run-coverage ./bin/report; do
    if "$command" > "$work/session.log" 2>&1; then exit 1; fi
    grep -F 'session unavailable' "$work/session.log"
    if grep -F "$address" "$work/session.log"; then exit 1; fi
done

# Recover A, then select B in a separate project while A is still serving requests.
./install.sh
first=$(docker compose port web 8080)
curl -fsS "http://$first/" > /dev/null
MARKO_APP="$second" COMPOSE_PROJECT_NAME="$other" ./install.sh
address=$(docker compose -p "$other" port web 8080)
curl -fsS "http://$address/" > /dev/null
curl -fsS "http://$address/catalog.css" | cmp - "$second/public/catalog.css"
curl -fsS "http://$first/catalog.css" | cmp - "$MARKO_APP/public/catalog.css"

if MARKO_APP='' ./bin/run-coverage > "$work/session.log" 2>&1; then exit 1; fi
grep -F "http://$address" "$work/session.log"
printf -v export_command 'MARKO_APP=%q COMPOSE_PROJECT_NAME=%q ./bin/report' "$second" "$other"
grep -F "$export_command" "$work/session.log"
if MARKO_APP='' COMPOSE_PROJECT_NAME="$project" ./bin/report > "$work/session.log" 2>&1; then exit 1; fi
grep -F 'COMPOSE_PROJECT_NAME differs' "$work/session.log"
MARKO_APP="$second" COMPOSE_PROJECT_NAME="$other" ./bin/report
grep -Fq 'public/second.js' coverage/coverage-summary.json
# With no shell overrides, the saved project must still win over A in .env.
MARKO_APP='' ./bin/report "$work/restored"
grep -Fq 'public/second.js' "$work/restored/coverage-summary.json"
