# shellcheck shell=bash
#
# Functions for the tests of the Docker image. The tests use one container and
# one volume, and remove them at the end. All requests run in the container,
# so the tests use no port of the host. They need docker and jq.

APP="snapsbrew"
CLI="snapsbrew"
# The doctor checks that must be "ok": the queue worker and the scheduler run.
HEARTBEATS=(queue_heartbeat scheduler_heartbeat)

NAME="$APP-test-$$"
FAILED=0

remove_container() {
    docker rm -f "$NAME" >/dev/null 2>&1 || true
}

cleanup() {
    remove_container
    docker volume rm "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT

pass() {
    printf 'ok    %s\n' "$1"
}

fail() {
    FAILED=$((FAILED + 1))
    printf 'FAIL  %s\n' "$1"
}

assert_same() {
    if [ "$2" = "$3" ]; then
        pass "$1"
    else
        fail "$1 (expected \"$2\", found \"$3\")"
    fi
}

# Shows the log of the container and stops the test.
stop() {
    printf 'FAIL  %s\n' "$1"
    docker logs --tail 80 "$NAME" 2>&1 || true
    exit 1
}

# Starts the image with the volume and no variables, as the docker run command
# of the README does. Then waits until the health check of the image passes.
start() {
    docker run -d --name "$NAME" -v "$NAME:/data" "$1" >/dev/null
    local health="" deadline=$((SECONDS + 300))
    while [ "$SECONDS" -lt "$deadline" ]; do
        health="$(docker inspect -f '{{.State.Status}} {{.State.Health.Status}}' "$NAME")"
        case "$health" in
            "running healthy")
                pass "$1 starts and is healthy"
                return
                ;;
            "running starting") sleep 1 ;;
            *) stop "$1 does not run: $health" ;;
        esac
    done
    stop "$1 is not healthy after 300 seconds"
}

# Runs a command of the app with --json, and prints the JSON. The exit code of
# doctor is not 0 when a check fails, and the JSON has the reason.
app_json() {
    local command="$1"
    shift
    docker exec "$NAME" php artisan "$CLI:$command" --json "$@" || true
}

# Prints the HTTP status of a page of the app.
http_status() {
    docker exec "$NAME" curl -s -o /dev/null -w '%{http_code}' "http://localhost:8080$1"
}

# The queue worker and the scheduler write their first heartbeat in the first
# two minutes. Then no doctor check can have the status "fail".
assert_doctor() {
    local report="" missing="" id deadline=$((SECONDS + 180))
    while [ "$SECONDS" -lt "$deadline" ]; do
        report="$(app_json doctor)"
        missing=""
        for id in "${HEARTBEATS[@]}"; do
            [ "$(jq -r --arg id "$id" '.data.checks[] | select(.id == $id) | .status' <<<"$report")" = "ok" ] || missing="$missing $id"
        done
        [ -z "$missing" ] && break
        sleep 5
    done
    assert_same "doctor: the queue worker and the scheduler run" "" "$missing"
    assert_same "doctor: no check fails" "" "$(jq -r '[.data.checks[] | select(.status == "fail") | "\(.id): \(.message)"] | join(", ")' <<<"$report")"
    jq -r '.data.checks[] | select(.status == "warn") | "      warning \(.id): \(.message)"' <<<"$report"
}

finish() {
    if [ "$FAILED" -gt 0 ]; then
        stop "$FAILED checks failed"
    fi
    printf '\nAll checks passed.\n'
}
