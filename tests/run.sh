#!/usr/bin/env bash
# Offline test run: starts a mock OVH API on a free local port (clock 3600 s
# ahead, to prove drift correction), runs the module assertions, then starts a
# second mock with persistent state for the auto-renew CLI assertions. Exits
# non-zero on any failure.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
mock_pid=""
port=""

cleanup() {
    if [[ -n "$mock_pid" ]]; then
        kill "$mock_pid" 2>/dev/null || true
        wait "$mock_pid" 2>/dev/null || true
    fi
    rm -rf "$work"
}
trap cleanup EXIT

start_mock() {
    local log="$1"
    local state="$2"
    local out="$3"
    port="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);')"
    if [[ -n "$state" ]]; then
        MOCK_OVH_REQUEST_LOG="$log" MOCK_OVH_STATE_FILE="$state" MOCK_OVH_TIME_OFFSET=3600 \
            php -S "127.0.0.1:$port" "$root/tests/mock-ovh.php" > "$out" 2>&1 &
    else
        MOCK_OVH_REQUEST_LOG="$log" MOCK_OVH_TIME_OFFSET=3600 \
            php -S "127.0.0.1:$port" "$root/tests/mock-ovh.php" > "$out" 2>&1 &
    fi
    mock_pid=$!
    local ready=0
    for _ in $(seq 1 50); do
        if php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$port"; then
            ready=1
            break
        fi
        sleep 0.1
    done
    if [[ "$ready" -ne 1 ]]; then
        echo "FAIL  mock OVH API did not start on port $port"
        cat "$out"
        exit 1
    fi
}

stop_mock() {
    if [[ -n "$mock_pid" ]]; then
        kill "$mock_pid" 2>/dev/null || true
        wait "$mock_pid" 2>/dev/null || true
        mock_pid=""
    fi
}

echo "== php -l (module, script and tests)"
for f in "$root"/modules/registrars/ovhsync/*.php "$root"/scripts/ovh-autorenew.php "$root"/tests/*.php; do
    php -l "$f" >/dev/null || { echo "FAIL  php -l $f"; exit 1; }
    echo "PASS  php -l ${f#"$root"/}"
done

log="$work/requests.jsonl"
: > "$log"
start_mock "$log" "" "$work/mock.out"
: > "$log"

echo "== assertions (mock OVH API on 127.0.0.1:$port)"
php "$root/tests/run-tests.php" "http://127.0.0.1:$port" "$log"

stop_mock

cli_log="$work/cli-requests.jsonl"
state_file="$work/mock-state.json"
: > "$cli_log"
start_mock "$cli_log" "$state_file" "$work/mock-cli.out"

echo "== auto-renew CLI assertions (mock OVH API on 127.0.0.1:$port)"
php "$root/tests/run-autorenew-tests.php" "http://127.0.0.1:$port/1.0" "$cli_log" "$state_file"
