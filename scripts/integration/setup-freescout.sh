#!/usr/bin/env bash
# Sets up a fresh FreeScout checkout at FREESCOUT_TAG, installs ModuleManager
# from MODULE_SRC into Modules/ModuleManager, runs migrations, creates an admin
# user, and starts PHP's built-in server.
#
# Never modifies MODULE_SRC. When GITHUB_TOKEN is set, only the test copy of
# ModuleManagerServiceProvider.php is patched to pass the token from the server
# environment to api.github.com clients. The token is never printed or written
# to disk.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

MODULE_SRC="${MODULE_SRC:-$REPO_ROOT}"
FREESCOUT_TAG="${FREESCOUT_TAG:?FREESCOUT_TAG must be set}"
WORK_DIR="${WORK_DIR:-/tmp/fs-testbed}"
FREESCOUT_DIR="${FREESCOUT_DIR:-$WORK_DIR/fs}"
APP_HOST="${APP_HOST:-127.0.0.1}"
APP_PORT="${APP_PORT:-8099}"

DB_CONNECTION="${DB_CONNECTION:-mysql}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_DATABASE="${DB_DATABASE:-freescout}"
DB_USERNAME="${DB_USERNAME:-freescout}"
DB_PASSWORD="${DB_PASSWORD:-}"

ADMIN_EMAIL="${ADMIN_EMAIL:-t@example.com}"
ADMIN_CRED_FILE="${ADMIN_CRED_FILE:-$WORK_DIR/admin.cred}"
PHP_BIN="${PHP_BIN:-php}"

log_infra_error() {
    local msg="$1"
    printf '[INFRA/GITHUB] %s\n' "$msg" >&2
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        printf '::error title=GitHub/Network Outage::[INFRA/GITHUB] %s\n' "$msg" >&2
    fi
}

log_fail() {
    local msg="$1"
    printf '[SETUP FAILED] %s\n' "$msg" >&2
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        printf '::error title=Integration Setup Failed::[SETUP FAILED] %s\n' "$msg" >&2
    fi
}

if ! [[ "$FREESCOUT_TAG" =~ ^[0-9A-Za-z._-]+$ ]]; then
    log_fail "Invalid FREESCOUT_TAG: ${FREESCOUT_TAG}"
    exit 1
fi

if [ ! -d "$MODULE_SRC" ]; then
    log_fail "MODULE_SRC does not exist: ${MODULE_SRC}"
    exit 1
fi

mkdir -p "$WORK_DIR"
rm -rf "$FREESCOUT_DIR"

printf 'Cloning FreeScout tag %s into %s...\n' "$FREESCOUT_TAG" "$FREESCOUT_DIR"
CLONE_ERR="$WORK_DIR/clone.err"
set +e
git -c advice.detachedHead=false clone -q --depth 1 --branch "$FREESCOUT_TAG" \
    https://github.com/freescout-help-desk/freescout.git "$FREESCOUT_DIR" 2>"$CLONE_ERR"
CLONE_EXIT=$?
set -e

if [ "$CLONE_EXIT" -ne 0 ]; then
    CLONE_MSG="$(cat "$CLONE_ERR" 2>/dev/null || true)"
    printf '%s\n' "$CLONE_MSG" >&2
    if printf '%s' "$CLONE_MSG" | grep -qiE 'could not resolve|unable to access|connection|timed out|500|502|503|504|rate limit|gnutls|ssl|tls'; then
        log_infra_error "Failed to clone FreeScout ${FREESCOUT_TAG} due to GitHub or network error."
        exit 75
    fi
    log_fail "Failed to clone FreeScout tag ${FREESCOUT_TAG} (git exit ${CLONE_EXIT})."
    exit 1
fi
rm -f "$CLONE_ERR"

printf 'Copying ModuleManager from %s into %s/Modules/ModuleManager...\n' "$MODULE_SRC" "$FREESCOUT_DIR"
mkdir -p "$FREESCOUT_DIR/Modules/ModuleManager"
if git -C "$MODULE_SRC" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    (
        cd "$MODULE_SRC"
        git ls-files -z --cached --others --exclude-standard | tar c --null -T -
    ) | tar x -C "$FREESCOUT_DIR/Modules/ModuleManager"
else
    cp -a "$MODULE_SRC/." "$FREESCOUT_DIR/Modules/ModuleManager/"
fi

# Authenticate api.github.com calls from the test copy only, keeping the token
# strictly in the PHP server's process environment.
TOKEN="${GITHUB_TOKEN:-${GH_TOKEN:-}}"
if [ -n "$TOKEN" ]; then
    PROVIDER_FILE="$FREESCOUT_DIR/Modules/ModuleManager/Providers/ModuleManagerServiceProvider.php"
    "$PHP_BIN" -- "$PROVIDER_FILE" <<'PHP'
<?php
$path = $argv[1];
$src = file_get_contents($path);
if ($src === false) {
    fwrite(STDERR, "Could not read provider file.\n");
    exit(1);
}
$count = 0;
$clientExpr = 'new Client(["headers" => ["Authorization" => "Bearer " . getenv("INTEGRATION_GH_TOKEN")]])';
foreach (['GithubRepoResolver', 'UpdateChecker'] as $class) {
    $needle = "new {$class}(new Client())";
    $replacement = "new {$class}({$clientExpr})";
    $n = 0;
    $src = str_replace($needle, $replacement, $src, $n);
    $count += $n;
}
if ($count !== 2) {
    fwrite(STDERR, "Expected to patch 2 GitHub API clients in test copy, patched {$count}.\n");
    exit(1);
}
if (file_put_contents($path, $src) === false) {
    fwrite(STDERR, "Could not write patched provider file.\n");
    exit(1);
}
PHP
    "$PHP_BIN" -l "$PROVIDER_FILE" >/dev/null
    printf 'Patched test copy of ModuleManagerServiceProvider.php to authenticate api.github.com calls.\n'
fi

cd "$FREESCOUT_DIR"
cp .env.example .env

"$PHP_BIN" -- \
    "$FREESCOUT_DIR/.env" \
    "http://${APP_HOST}:${APP_PORT}" \
    "$DB_CONNECTION" \
    "$DB_HOST" \
    "$DB_PORT" \
    "$DB_DATABASE" \
    "$DB_USERNAME" \
    "$DB_PASSWORD" <<'PHP'
<?php
$envPath = $argv[1];
$updates = [
    'APP_URL' => $argv[2],
    'DB_CONNECTION' => $argv[3],
    'DB_HOST' => $argv[4],
    'DB_PORT' => $argv[5],
    'DB_DATABASE' => $argv[6],
    'DB_USERNAME' => $argv[7],
    'DB_PASSWORD' => $argv[8],
];
$content = file_get_contents($envPath);
if ($content === false) {
    fwrite(STDERR, "Could not read .env\n");
    exit(1);
}
foreach ($updates as $key => $val) {
    $pattern = '/^' . preg_quote($key, '/') . '=.*/m';
    $line = $key . '=' . $val;
    if (preg_match($pattern, $content)) {
        $content = preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $content, 1);
    } else {
        $content .= "\n" . $line . "\n";
    }
}
file_put_contents($envPath, $content);
PHP

if [ -n "${ADMIN_PASSWORD:-}" ]; then
    ADMIN_SECRET="$ADMIN_PASSWORD"
else
    ADMIN_SECRET="$(python3 -c 'import secrets; print(secrets.token_hex(16))')"
fi
umask 077
printf '%s\n' "$ADMIN_SECRET" > "$ADMIN_CRED_FILE"
umask 022

printf 'Generating app key, migrating database, and creating admin user...\n'
"$PHP_BIN" artisan key:generate --force >/dev/null
"$PHP_BIN" artisan migrate --force >/dev/null
"$PHP_BIN" -- "$FREESCOUT_DIR" "$ADMIN_EMAIL" "$ADMIN_CRED_FILE" <<'PHP'
<?php
chdir($argv[1]);
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$secret = trim((string) file_get_contents($argv[3]));
$exitCode = $kernel->call('freescout:create-user', [
    '--role' => 'admin',
    '--firstName' => 'Integration',
    '--lastName' => 'Admin',
    '--email' => $argv[2],
    '--password' => $secret,
    '--no-interaction' => true,
]);
if ($exitCode !== 0) {
    fwrite(STDERR, "freescout:create-user failed with exit code {$exitCode}\n");
    exit($exitCode);
}
PHP

SERVER_LOG="$WORK_DIR/server.log"
PID_FILE="$WORK_DIR/server.pid"
rm -f "$SERVER_LOG" "$PID_FILE"

printf 'Starting PHP built-in server on http://%s:%s...\n' "$APP_HOST" "$APP_PORT"
(
    cd "$FREESCOUT_DIR/public"
    INTEGRATION_GH_TOKEN="$TOKEN" \
        nohup "$PHP_BIN" -S "${APP_HOST}:${APP_PORT}" "$FREESCOUT_DIR/server.php" \
        >"$SERVER_LOG" 2>&1 < /dev/null &
    printf '%s\n' "$!" > "$PID_FILE"
)
SERVER_PID="$(cat "$PID_FILE")"

READY=0
for ((i = 0; i < 40; i++)); do
    if ! kill -0 "$SERVER_PID" 2>/dev/null; then
        break
    fi
    HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://${APP_HOST}:${APP_PORT}/login" || true)"
    if [ "$HTTP_CODE" = "200" ]; then
        READY=1
        break
    fi
    sleep 0.5
done

if [ "$READY" -ne 1 ]; then
    log_fail "FreeScout server failed to become ready on http://${APP_HOST}:${APP_PORT}/login"
    if [ -f "$SERVER_LOG" ]; then
        printf '=== Server log ===\n' >&2
        cat "$SERVER_LOG" >&2
    fi
    exit 1
fi

printf 'FreeScout %s is ready at http://%s:%s (pid %s).\n' "$FREESCOUT_TAG" "$APP_HOST" "$APP_PORT" "$SERVER_PID"
