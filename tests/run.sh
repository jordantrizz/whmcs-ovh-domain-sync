#!/usr/bin/env bash
# Offline test run for the ovhsync module: starts the mock OVH API on a free
# local port (clock 3600 s ahead, to prove drift correction), runs the PHP
# assertions against it, then stops the mock. Exits non-zero on any failure.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
mock_pid=""

cleanup() {
    if [[ -n "$mock_pid" ]]; then
        kill "$mock_pid" 2>/dev/null || true
        wait "$mock_pid" 2>/dev/null || true
    fi
    rm -rf "$work"
}
trap cleanup EXIT

echo "== php -l (module and tests)"
for f in "$root"/modules/registrars/ovhsync/*.php "$root"/tests/*.php; do
    php -l "$f" >/dev/null || { echo "FAIL  php -l $f"; exit 1; }
    echo "PASS  php -l ${f#"$root"/}"
done

port="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);')"
log="$work/requests.jsonl"
: > "$log"

MOCK_OVH_REQUEST_LOG="$log" MOCK_OVH_TIME_OFFSET=3600 \
    php -S "127.0.0.1:$port" "$root/tests/mock-ovh.php" > "$work/mock.out" 2>&1 &
mock_pid=$!

for _ in $(seq 1 50); do
    if php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$port"; then
        break
    fi
    sleep 0.1
done
php -r 'exit(@fsockopen("127.0.0.1", (int) $argv[1]) ? 0 : 1);' "$port" || {
    echo "FAIL  mock OVH API did not start on port $port"
    cat "$work/mock.out"
    exit 1
}
: > "$log"

echo "== assertions (mock OVH API on 127.0.0.1:$port)"
php "$root/tests/run-tests.php" "http://127.0.0.1:$port" "$log"
