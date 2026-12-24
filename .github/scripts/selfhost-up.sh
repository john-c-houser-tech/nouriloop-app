#!/usr/bin/env bash
#
# CI only: builds and starts the self-host stack, and waits for its health checks.
#
# Now and then something on GitHub's machine already holds port 80 or 443 (twice on
# 2026-12-24, not known what). Then this prints what holds it, waits up to a minute for the
# port to be free, and starts the stack once more. Any other failure fails at once.

set -euo pipefail

log=$(mktemp)

start() {
    docker compose up -d --wait --wait-timeout 300 2>&1 | tee "$log"
}

holders() {
    sudo ss -Hanptu '( sport = :80 or sport = :443 )'
}

docker compose build
start && exit
grep -q 'failed to bind host port' "$log" || exit 1

held=$(holders)
echo "::warning title=A port was taken on GitHub's machine::The stack is started once more. The step's log shows what held it."
echo "Holding port 80 or 443:"
echo "${held:-nothing any more}"
for _ in {1..12}; do
    [ -n "$(holders)" ] || break
    sleep "${PORT_WAIT_SECONDS:-5}"
done
start
