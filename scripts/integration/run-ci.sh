#!/usr/bin/env bash
# CI / generic entrypoint: sets up FreeScout against an already-running DB
# (e.g. GitHub Actions MariaDB service container), runs the full integration
# test suite, and stops the PHP server on exit.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WORK_DIR="${WORK_DIR:-/tmp/fs-integration}"
export WORK_DIR

cleanup() {
    local pid_file="$WORK_DIR/server.pid"
    if [ -f "$pid_file" ]; then
        local pid
        pid="$(cat "$pid_file" 2>/dev/null || true)"
        if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
        rm -f "$pid_file"
    fi
}
trap cleanup EXIT

"$SCRIPT_DIR/setup-freescout.sh"
"$SCRIPT_DIR/run-integration.sh"
