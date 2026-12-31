#!/usr/bin/env bash
# Runs the real-FreeScout integration test locally with no root or Docker
# required, using static PHP 8.2 + embedded PostgreSQL under /tmp/fs-testbed.
#
# Usage:
#   ./scripts/integration/run-local.sh [freescout-tag] [module-src-dir]
#
# Examples:
#   ./scripts/integration/run-local.sh                 # newest FreeScout release
#   ./scripts/integration/run-local.sh 1.8.239         # pre-rename FreeScout
#   ./scripts/integration/run-local.sh 1.8.257 /path/to/checkout
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

FREESCOUT_TAG="${1:-}"
MODULE_SRC="${2:-$REPO_ROOT}"

WORK_DIR="${WORK_DIR:-/tmp/fs-testbed}"
APP_HOST="${APP_HOST:-127.0.0.1}"
APP_PORT="${APP_PORT:-8099}"
PG_PORT="${PG_PORT:-55433}"
PHP_VERSION="${PHP_VERSION:-8.2.32}"

# Respect any already-running local testbed on port 8099 / /tmp/fs-testbed.
if ss -ltn 2>/dev/null | grep -qE "[:.]${APP_PORT}[[:space:]]"; then
    printf 'Port %s is already in use by another testbed instance. Wait for it to finish.\n' "$APP_PORT" >&2
    exit 1
fi
if [ -f "$WORK_DIR/data/postmaster.pid" ]; then
    PG_PID="$(head -n 1 "$WORK_DIR/data/postmaster.pid" 2>/dev/null || true)"
    if [ -n "$PG_PID" ] && kill -0 "$PG_PID" 2>/dev/null; then
        printf 'Embedded PostgreSQL in %s (pid %s) is already running. Wait for it to finish.\n' "$WORK_DIR" "$PG_PID" >&2
        exit 1
    fi
fi

mkdir -p "$WORK_DIR/php" "$WORK_DIR/pg"

if [ -z "${PHP_BIN:-}" ]; then
    if [ ! -x "$WORK_DIR/php/php" ]; then
        printf 'Downloading static PHP %s into %s/php...\n' "$PHP_VERSION" "$WORK_DIR"
        curl -sfL "https://dl.static-php.dev/static-php-cli/common/php-${PHP_VERSION}-cli-linux-x86_64.tar.gz" \
            | tar xz -C "$WORK_DIR/php"
    fi
    PHP_BIN="$WORK_DIR/php/php"
fi
export PHP_BIN
PHP_DIR="$(dirname "$PHP_BIN")"
export PATH="${PHP_DIR}:$PATH"

PG_NATIVE="${PG_NATIVE:-$WORK_DIR/pg/node_modules/@embedded-postgres/linux-x64/native}"
if [ ! -d "$PG_NATIVE" ]; then
    printf 'Installing embedded PostgreSQL into %s/pg...\n' "$WORK_DIR"
    (
        cd "$WORK_DIR/pg"
        npm init -y >/dev/null
        npm install --ignore-scripts @embedded-postgres/linux-x64 >/dev/null
        cd "$PG_NATIVE"
        node -e '
            const fs = require("fs");
            const p = require("path");
            for (const {source, target} of JSON.parse(fs.readFileSync("pg-symlinks.json", "utf8"))) {
                const t = target.replace(/^native\//, "");
                const s = source.replace(/^native\//, "");
                try { fs.symlinkSync(p.relative(p.dirname(t), s), t); } catch (e) {}
            }
        '
        chmod +x bin/*
    )
fi

if [ -z "${GITHUB_TOKEN:-}" ] && command -v gh >/dev/null 2>&1; then
    GITHUB_TOKEN="$(gh auth token 2>/dev/null || true)"
    export GITHUB_TOKEN
fi

if [ -z "$FREESCOUT_TAG" ]; then
    FREESCOUT_TAG="$("$SCRIPT_DIR/resolve-freescout-tag.sh")"
    printf 'Resolved newest FreeScout release tag: %s\n' "$FREESCOUT_TAG"
fi

PG_STARTED=0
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
    if [ "$PG_STARTED" -eq 1 ] && [ -d "$WORK_DIR/data" ]; then
        LD_LIBRARY_PATH="$PG_NATIVE/lib" "$PG_NATIVE/bin/pg_ctl" \
            -m immediate -D "$WORK_DIR/data" stop >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

rm -rf "$WORK_DIR/data"
LD_LIBRARY_PATH="$PG_NATIVE/lib" "$PG_NATIVE/bin/initdb" \
    -D "$WORK_DIR/data" -U fs --auth=trust -E UTF8 >/dev/null
LD_LIBRARY_PATH="$PG_NATIVE/lib" "$PG_NATIVE/bin/pg_ctl" \
    -w -D "$WORK_DIR/data" \
    -o "-p ${PG_PORT} -k ${WORK_DIR} -c listen_addresses=127.0.0.1" \
    -l "$WORK_DIR/pg.log" start >/dev/null
PG_STARTED=1

"$PHP_BIN" -- "$PG_PORT" <<'PHP'
<?php
$pdo = new PDO('pgsql:host=127.0.0.1;port=' . $argv[1] . ';dbname=postgres', 'fs', '');
$pdo->exec('CREATE DATABASE fsdb');
PHP

export WORK_DIR
export FREESCOUT_DIR="$WORK_DIR/fs"
export MODULE_SRC
export FREESCOUT_TAG
export APP_HOST
export APP_PORT
export DB_CONNECTION="pgsql"
export DB_HOST="127.0.0.1"
export DB_PORT="$PG_PORT"
export DB_DATABASE="fsdb"
export DB_USERNAME="fs"
export DB_PASSWORD=""

"$SCRIPT_DIR/setup-freescout.sh"
"$SCRIPT_DIR/run-integration.sh"
