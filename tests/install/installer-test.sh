#!/usr/bin/env bash
#
# Tests for install.sh. The tests put stub commands (docker, ss, getent,
# uname) first in PATH, so they need no Docker and change nothing.
#
#   bash tests/install/installer-test.sh

# The stub bodies are single-quoted on purpose: the stub expands them, not this script.
# shellcheck disable=SC2016

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
INSTALLER="$ROOT/install.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

PASSED=0
FAILED=0
BIN=""
OUTPUT=""

# ---------------------------------------------------------------------------
# Stubs
# ---------------------------------------------------------------------------

stub() {
    local name="$1" body="$2"
    # Remove the link first. A write through the link changes the real tool.
    rm -f "${BIN:?}/$name"
    printf '#!/usr/bin/env bash\n%s\n' "$body" >"$BIN/$name"
    chmod +x "$BIN/$name"
}

# Makes a bin folder with links to the real tools, but with no docker. The
# server is Linux on amd64, and all its ports are free.
new_server() {
    BIN="$WORK/$1/bin"
    mkdir -p "$BIN"
    local tool path
    for tool in bash sh env cat sed grep awk tr date mktemp rm sort head tail cut wc sleep dirname basename; do
        path="$(type -P "$tool" 2>/dev/null || true)"
        [ -n "$path" ] && ln -sf "$path" "$BIN/$tool"
    done
    stub uname 'case "${1:-}" in -m) echo x86_64 ;; *) echo Linux ;; esac'
    stub ss 'exit 0'
    stub getent 'exit 0'
}

# A docker that works. It writes each call to docker.log. With "existing", it
# has a container from an earlier install on port 8080.
docker_works() {
    local container="exit 1"
    [ "${1:-}" = "existing" ] && container="exit 0"
    stub docker "
echo \"\$*\" >>\"$WORK/docker.log\"
case \"\$1\" in
    info) echo 27.3.1 ;;
    compose) echo 2.29.7 ;;
    container) $container ;;
    port) echo '8080/tcp -> 0.0.0.0:8080' ;;
    inspect) echo true ;;
    exec) case \"\$*\" in *setup-url*) echo 'http://localhost:8080/setup?token=abc123' ;; esac ;;
esac
exit 0"
    : >"$WORK/docker.log"
}

port_is_used() {
    stub ss "case \"\$*\" in *\":$1\") echo LISTEN ;; esac"
}

# Runs the installer with the stub folder as the only PATH. The last line of
# OUTPUT is the exit code.
install_with() {
    local code=0
    OUTPUT="$(PATH="$BIN" SB_LOG_FILE="$WORK/install.log" NO_COLOR=1 bash "$INSTALLER" --non-interactive "$@" </dev/null 2>&1)" || code=$?
    OUTPUT="$OUTPUT"$'\n'"exit code $code"
}

docker_calls() {
    cat "$WORK/docker.log"
}

# ---------------------------------------------------------------------------
# Assertions
# ---------------------------------------------------------------------------

pass() {
    PASSED=$((PASSED + 1))
    printf 'ok    %s\n' "$1"
}

fail() {
    FAILED=$((FAILED + 1))
    printf 'FAIL  %s\n      %s\n      text:\n%s\n' "$1" "$2" "$3"
}

assert_contains() {
    if [[ "$2" == *"$3"* ]]; then pass "$1"; else fail "$1" "expected: $3" "$2"; fi
}

assert_not_contains() {
    if [[ "$2" != *"$3"* ]]; then pass "$1"; else fail "$1" "did not expect: $3" "$2"; fi
}

# ---------------------------------------------------------------------------
# Tests
# ---------------------------------------------------------------------------

test_missing_docker_stops_with_a_hint() {
    new_server missing-docker
    install_with --domain=localhost
    assert_contains "missing Docker: the install stops" "$OUTPUT" "Error: Docker is not installed."
    assert_contains "missing Docker: the fix names get.docker.com" "$OUTPUT" "https://get.docker.com"
    assert_contains "missing Docker: the exit code is 1" "$OUTPUT" "exit code 1"
}

test_a_user_without_socket_access_gets_a_fix() {
    new_server socket-denied
    stub docker 'echo "permission denied while trying to connect to the Docker daemon socket" >&2; exit 1'
    install_with --domain=localhost
    assert_contains "socket denied: the install stops" "$OUTPUT" "Error: Your user cannot use Docker."
    assert_contains "socket denied: the fix names sudo" "$OUTPUT" "Run the script with sudo"
}

test_a_stopped_daemon_gets_a_fix() {
    new_server daemon-stopped
    stub docker 'echo "Cannot connect to the Docker daemon" >&2; exit 1'
    install_with --domain=localhost
    assert_contains "stopped daemon: the install stops" "$OUTPUT" "Error: The Docker daemon does not answer."
}

test_an_unsupported_cpu_stops() {
    new_server old-cpu
    docker_works
    stub uname 'case "${1:-}" in -m) echo armv7l ;; *) echo Linux ;; esac'
    install_with --domain=localhost
    assert_contains "old CPU: the install stops" "$OUTPUT" "Error: The CPU architecture armv7l is not supported."
}

test_a_wrong_domain_stops_before_docker() {
    new_server wrong-domain
    docker_works
    install_with --domain=not_a_domain
    assert_contains "wrong domain: the install stops" "$OUTPUT" '"not_a_domain" is not a valid domain.'
    assert_not_contains "wrong domain: does not start a container" "$(docker_calls)" "run -d"
}

test_an_unknown_option_stops() {
    new_server unknown-option
    docker_works
    install_with --nope
    assert_contains "unknown option: the install stops" "$OUTPUT" "Error: Unknown option: --nope"
}

test_a_dry_run_changes_nothing() {
    new_server dry-run
    docker_works
    install_with --domain=localhost --dry-run
    assert_contains "dry run: prints the run command" "$OUTPUT" "docker run -d --name snapsbrew --restart unless-stopped -p 8080:8080 -v snapsbrew:/data ghcr.io/amedina068/snapsbrew:latest"
    assert_contains "dry run: the exit code is 0" "$OUTPUT" "exit code 0"
    assert_not_contains "dry run: does not download" "$(docker_calls)" "pull"
    assert_not_contains "dry run: does not start a container" "$(docker_calls)" "run -d"
}

test_a_localhost_install_shows_the_setup_url() {
    new_server localhost
    docker_works
    install_with --domain=localhost
    assert_contains "localhost: starts the container" "$(docker_calls)" "run -d --name snapsbrew --restart unless-stopped -p 8080:8080 -v snapsbrew:/data ghcr.io/amedina068/snapsbrew:latest"
    assert_contains "localhost: shows the setup URL" "$OUTPUT" "http://localhost:8080/setup?token=abc123"
    assert_contains "localhost: the exit code is 0" "$OUTPUT" "exit code 0"
}

test_a_used_port_moves_to_the_next_port() {
    new_server used-port
    docker_works
    port_is_used 8080
    install_with --domain=localhost
    assert_contains "used port: takes port 8081" "$(docker_calls)" "-p 8081:8080"
    assert_contains "used port: gives the URL to the app" "$(docker_calls)" "-e APP_URL=http://localhost:8081"
    assert_contains "used port: the setup URL has the new port" "$OUTPUT" "http://localhost:8081/setup?token=abc123"
}

test_a_domain_install_uses_https() {
    new_server domain
    docker_works
    install_with --domain=https://App.Example.com/
    assert_contains "domain: publishes ports 80 and 443" "$(docker_calls)" "-p 80:80 -p 443:443 -p 443:443/udp"
    assert_contains "domain: gives the domain to the app" "$(docker_calls)" "-e APP_DOMAIN=app.example.com"
    assert_contains "domain: the setup URL uses HTTPS" "$OUTPUT" "https://app.example.com/setup?token=abc123"
}

test_a_domain_install_needs_the_https_port() {
    new_server used-https-port
    docker_works
    port_is_used 443
    install_with --domain=app.example.com
    assert_contains "used port 443: the install stops" "$OUTPUT" "Error: Port 443 is in use."
    assert_not_contains "used port 443: does not start a container" "$(docker_calls)" "run -d"
}

test_an_upgrade_replaces_the_container_and_keeps_the_volume() {
    new_server upgrade
    docker_works existing
    port_is_used 8080
    install_with --domain=localhost
    assert_contains "upgrade: removes the old container" "$(docker_calls)" "rm -f snapsbrew"
    assert_contains "upgrade: keeps port 8080" "$(docker_calls)" "-p 8080:8080"
    assert_contains "upgrade: uses the same volume" "$(docker_calls)" "-v snapsbrew:/data"
    assert_not_contains "upgrade: does not remove the volume" "$(docker_calls)" "volume rm"
}

test_a_container_that_stops_fails_the_install() {
    new_server container-stops
    stub docker 'case "$1" in info) echo 27.3.1 ;; compose) echo 2.29.7 ;; container) exit 1 ;; inspect) echo false ;; esac'
    install_with --domain=localhost
    assert_contains "stopped container: the install stops" "$OUTPUT" "Error: The container stopped."
    assert_contains "stopped container: the exit code is 1" "$OUTPUT" "exit code 1"
}

test_a_failed_download_stops_the_install() {
    new_server failed-download
    stub docker 'case "$1" in info) echo 27.3.1 ;; compose) echo 2.29.7 ;; *) exit 1 ;; esac'
    install_with --domain=localhost
    assert_contains "failed download: the install stops" "$OUTPUT" "Error: Docker cannot download ghcr.io/amedina068/snapsbrew:latest."
}

# Run each function with a name that starts with "test_".
for test in $(compgen -A function test_); do
    "$test"
done

printf '\n%d passed, %d failed\n' "$PASSED" "$FAILED"
[ "$FAILED" -eq 0 ]
