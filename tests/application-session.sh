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
installer=''
cleanup() {
    if [[ -n $installer ]]; then
        touch "$work/resume"
        wait "$installer" || true
    fi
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

# Pause the first installer after the container is healthy, just before it
# reads the port. The same wrapper simulates a failed lookup later.
mkdir "$work/intercept"
export REAL_DOCKER
REAL_DOCKER=$(command -v docker)
cat > "$work/intercept/docker" <<'STUB'
#!/usr/bin/env bash
if [[ $* == 'compose port web 8080' ]]; then
    [[ -n ${PAUSE_DIR:-} ]] || exit 1
    touch "$PAUSE_DIR/ready"
    until [[ -e "$PAUSE_DIR/resume" ]]; do
        (( SECONDS < 60 )) || exit 1
        sleep 0.1
    done
fi
exec "$REAL_DOCKER" "$@"
STUB
chmod +x "$work/intercept/docker"
PATH="$work/intercept:$PATH" PAUSE_DIR="$work" ./install.sh &
installer=$!
until [[ -e "$work/ready" ]]; do
    kill -0 "$installer" || exit 1
    sleep 0.1
done
address=$(docker compose port web 8080)
if MARKO_APP="$second" ./install.sh > "$work/session.log" 2>&1; then
    echo 'Concurrent installer replaced the first application' >&2
    exit 1
fi
grep -F 'workflow.lock' "$work/session.log"
test -f ".runtime/$project.installing"
test ! -e .runtime/install-profile
touch "$work/resume"
wait "$installer"
installer=''
test ! -e .runtime/workflow.lock
test ! -e ".runtime/$project.installing"
printf 'v2 app %s %s\n1 application cypress external\n%s\n' "$project" "$address" "$(cd -- "$MARKO_APP" && pwd -P)" | cmp - .runtime/install-profile
curl -fsS "http://$address/catalog.css" | cmp - "$MARKO_APP/public/catalog.css"
curl -fsS "http://$address/" > /dev/null
./bin/report "$work/first-report"
if grep -Fq 'public/second.js' "$work/first-report/coverage-summary.json"; then exit 1; fi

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
# Reuse the same port and fail only after Compose has actually replaced A with B.
if PATH="$work/intercept:$PATH" MARKOLENS_PORT="${address##*:}" MARKO_APP="$second" ./install.sh; then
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
