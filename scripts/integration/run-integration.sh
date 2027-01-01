#!/usr/bin/env bash
# Runs the real-HTTP integration test against a running FreeScout instance:
#   1. Logs in as admin
#   2. Activates ModuleManager and verifies its settings page loads (200)
#   2b. If GITHUB_TOKEN (or GH_TOKEN) is set, saves it through the "GitHub
#      access" form, so every later GitHub call is authenticated. Asserts the
#      page shows a token is set and that the token is not in the page, the
#      FreeScout logs or the server log. Without a token, runs anonymously.
#   3. Saves lusky3/freescout-quiet-autoclosed at v1.0.1, installs, activates
#   4. Checks for updates, asserts the Update button is present, updates
#   5. Verifies post-update HTTP responses, filesystem, PHP class loading,
#      active state, public symlink, and ModuleManager self-health
#
# Exit codes:
#   0  - all assertions passed
#   1  - assertion / product failure
#   75 - GitHub API or network outage (distinguishable from product failures);
#        includes running out of rate limit. A rejected token is a failure.
#
# TOKEN_FORM=optional skips the token step (with a message) when the settings
# page has no token form, for testing releases that predate the setting. The
# default, required, makes a missing form a failure.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

WORK_DIR="${WORK_DIR:-/tmp/fs-testbed}"
FREESCOUT_DIR="${FREESCOUT_DIR:-$WORK_DIR/fs}"
APP_HOST="${APP_HOST:-127.0.0.1}"
APP_PORT="${APP_PORT:-8099}"
BASE_URL="http://${APP_HOST}:${APP_PORT}"

ADMIN_EMAIL="${ADMIN_EMAIL:-t@example.com}"
ADMIN_CRED_FILE="${ADMIN_CRED_FILE:-$WORK_DIR/admin.cred}"
if [ -n "${ADMIN_PASSWORD:-}" ]; then
    ADMIN_SECRET="$ADMIN_PASSWORD"
elif [ -f "$ADMIN_CRED_FILE" ]; then
    ADMIN_SECRET="$(cat "$ADMIN_CRED_FILE")"
else
    printf '[ASSERTION FAILED] ADMIN_PASSWORD not set and %s not found.\n' "$ADMIN_CRED_FILE" >&2
    exit 1
fi

TARGET_OWNER="${TARGET_OWNER:-lusky3}"
TARGET_REPO="${TARGET_REPO:-freescout-quiet-autoclosed}"
TARGET_ALIAS="${TARGET_ALIAS:-quietautoclosed}"
TARGET_INITIAL_TAG="${TARGET_INITIAL_TAG:-v1.0.1}"
TARGET_LABEL="${TARGET_LABEL:-quiettest}"
TARGET_NAME_FRAGMENT="${TARGET_NAME_FRAGMENT:-quiet}"
TARGET_EXPECTED_FILE="${TARGET_EXPECTED_FILE:-Public/img/icon.svg}"
TARGET_PUBLIC_ASSET="${TARGET_PUBLIC_ASSET:-/modules/quietautoclosed/img/icon.svg}"
CHECK_SELF="${CHECK_SELF:-1}"
TOKEN_FORM="${TOKEN_FORM:-required}"
IT_TOKEN="${GITHUB_TOKEN:-${GH_TOKEN:-}}"
TOKEN_FILE="$WORK_DIR/gh-token.tmp"
PHP_BIN="${PHP_BIN:-php}"

COOKIE_JAR="$WORK_DIR/cookies.txt"
PAGE_HTML="$WORK_DIR/page.html"
SETTINGS_HTML="$WORK_DIR/settings.html"
AJAX_JSON="$WORK_DIR/ajax.json"
RESP_HEADERS="$WORK_DIR/resp.headers"

TEST_FAILED=1

# Copies stdin to stdout with the GitHub token replaced by ***. Everything the
# diagnostics print from logs goes through it.
redact() {
    IT_TOKEN="$IT_TOKEN" python3 -c '
import os, sys
t = os.environ.get("IT_TOKEN", "")
d = sys.stdin.read()
sys.stdout.write(d.replace(t, "***") if t else d)
'
}

dump_diagnostics() {
    local exit_code=$?
    rm -f "$TOKEN_FILE"
    if [ "$TEST_FAILED" -eq 0 ] && [ "$exit_code" -eq 0 ]; then
        return 0
    fi
    dump_diagnostics_body "$exit_code" 2>&1 | redact >&2
}

dump_diagnostics_body() {
    local exit_code="$1"

    printf '\n========== DIAGNOSTICS (exit %s) ==========\n' "$exit_code" >&2
    printf '\n--- Modules/ listing (%s/Modules) ---\n' "$FREESCOUT_DIR" >&2
    if [ -d "$FREESCOUT_DIR/Modules" ]; then
        ls -la "$FREESCOUT_DIR/Modules" >&2 || true
        printf '\n--- Modules/*/module.json versions ---\n' >&2
        grep -H -E '"version"|"alias"' "$FREESCOUT_DIR"/Modules/*/module.json >&2 2>/dev/null || true
    else
        printf '(Modules directory missing)\n' >&2
    fi

    printf '\n--- public/modules/ listing ---\n' >&2
    if [ -d "$FREESCOUT_DIR/public/modules" ]; then
        ls -la "$FREESCOUT_DIR/public/modules" >&2 || true
    else
        printf '(public/modules directory missing)\n' >&2
    fi

    printf '\n--- FreeScout logs (%s/storage/logs/) ---\n' "$FREESCOUT_DIR" >&2
    if [ -d "$FREESCOUT_DIR/storage/logs" ]; then
        local found_log=0
        for log_file in "$FREESCOUT_DIR"/storage/logs/*.log; do
            if [ -f "$log_file" ]; then
                found_log=1
                printf '>>> %s <<<\n' "$log_file" >&2
                tail -n 200 "$log_file" >&2 || true
            fi
        done
        if [ "$found_log" -eq 0 ]; then
            printf '(no .log files found)\n' >&2
        fi
    else
        printf '(storage/logs directory missing)\n' >&2
    fi

    printf '\n--- Server log (%s/server.log) ---\n' "$WORK_DIR" >&2
    if [ -f "$WORK_DIR/server.log" ]; then
        tail -n 200 "$WORK_DIR/server.log" >&2 || true
    else
        printf '(server.log missing)\n' >&2
    fi
    printf '========== END DIAGNOSTICS ==========\n' >&2
}
trap dump_diagnostics EXIT

fail_assertion() {
    local msg="$1"
    printf '[ASSERTION FAILED] %s\n' "$msg" >&2
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        printf '::error title=Integration Assertion Failed::[ASSERTION FAILED] %s\n' "$msg" >&2
    fi
    exit 1
}

fail_infra() {
    local msg="$1"
    printf '[INFRA/GITHUB] %s\n' "$msg" >&2
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        printf '::error title=GitHub/Network Outage::[INFRA/GITHUB] %s\n' "$msg" >&2
    fi
    exit 75
}

fetch_page() {
    local path="$1"
    local out_file="$2"
    local http_code
    http_code="$(curl -sS --max-time 60 -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
        -D "$RESP_HEADERS" -o "$out_file" -w '%{http_code}' "${BASE_URL}/${path}")"
    printf '%s' "$http_code"
}

extract_csrf() {
    local html_file="$1"
    python3 - "$html_file" <<'PY'
import re
import sys

html = open(sys.argv[1], "r", encoding="utf-8", errors="replace").read()
for pattern in (
    r'name="csrf-token"\s+content="([^"]+)"',
    r'content="([^"]+)"\s+name="csrf-token"',
    r'name="_token"\s+value="([^"]+)"',
    r'value="([^"]+)"\s+name="_token"',
):
    m = re.search(pattern, html)
    if m:
        print(m.group(1))
        sys.exit(0)
sys.exit(1)
PY
}

get_csrf_from() {
    local path="$1"
    local code
    code="$(fetch_page "$path" "$PAGE_HTML")"
    if [ "$code" != "200" ]; then
        fail_assertion "GET /${path} returned HTTP ${code} while fetching CSRF token (expected 200)."
    fi
    local token
    if ! token="$(extract_csrf "$PAGE_HTML")"; then
        fail_assertion "Could not extract CSRF token from GET /${path}."
    fi
    printf '%s' "$token"
}

check_settings_alerts() {
    local step_name="$1"
    local html_file="$2"
    local alerts
    alerts="$(python3 - "$html_file" <<'PY'
import html
import re
import sys

content = open(sys.argv[1], "r", encoding="utf-8", errors="replace").read()
for m in re.finditer(r'<div[^>]*class="[^"]*alert-danger[^"]*"[^>]*>(.*?)</div>', content, re.S):
    text = " ".join(html.unescape(re.sub(r"<[^>]+>", " ", m.group(1))).split())
    if text:
        print(text)
PY
)"
    if [ -n "$alerts" ]; then
        # Running out of rate limit, even with a token, is an outage.
        if printf '%s' "$alerts" | grep -qi 'rate limit'; then
            fail_infra "GitHub rate limit during '${step_name}': ${alerts}"
        fi
        # Any other problem with the saved token (401, 403, 404) is a product
        # or test-setup failure, not an outage.
        if printf '%s' "$alerts" | grep -qi 'saved token'; then
            fail_assertion "GitHub rejected the token during '${step_name}': ${alerts}"
        fi
        if printf '%s' "$alerts" | grep -qiE 'rate limit|too many requests|could not reach github|could not download|github returned http (429|5[0-9]{2})|github refused|curl error|timed out|could not resolve host'; then
            fail_infra "GitHub or network error during '${step_name}': ${alerts}"
        fi
        fail_assertion "Error alert on settings page after '${step_name}': ${alerts}"
    fi
}

activate_module() {
    local alias="$1"
    local token
    token="$(get_csrf_from "modules/list")"
    local http_code
    http_code="$(curl -sS --max-time 60 -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
        -H 'X-Requested-With: XMLHttpRequest' \
        -H "X-CSRF-TOKEN: ${token}" \
        -d "action=activate&alias=${alias}" \
        -o "$AJAX_JSON" -w '%{http_code}' \
        "${BASE_URL}/modules/ajax")"

    if [ "$http_code" != "200" ]; then
        fail_assertion "POST /modules/ajax (activate ${alias}) returned HTTP ${http_code} (expected 200)."
    fi

    local status_msg
    status_msg="$(python3 - "$AJAX_JSON" <<'PY'
import json
import sys

try:
    data = json.load(open(sys.argv[1], "r", encoding="utf-8"))
except Exception as exc:
    print(f"INVALID_JSON:{exc}")
    sys.exit(0)

status = str(data.get("status", ""))
msg = str(data.get("msg", ""))
print(f"{status}|{msg}")
PY
)"

    local status="${status_msg%%|*}"
    local msg="${status_msg#*|}"
    if [ "$status" != "success" ]; then
        fail_assertion "Activating module '${alias}' failed (status='${status}', msg='${msg}')."
    fi
    printf 'Activated module %s via HTTP.\n' "$alias"
}

post_modulemanager() {
    local path="$1"
    shift
    local token
    token="$(get_csrf_from "app-settings/modulemanager")"
    local http_code
    http_code="$(curl -sS --max-time 120 -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
        --data-urlencode "_token=${token}" \
        "$@" \
        -D "$RESP_HEADERS" -o /dev/null -w '%{http_code}' \
        "${BASE_URL}/${path}")"
    if [ "$http_code" != "302" ]; then
        fail_assertion "POST /${path} returned HTTP ${http_code} (expected 302 redirect)."
    fi
}

mkdir -p "$WORK_DIR"
rm -f "$COOKIE_JAR" "$PAGE_HTML" "$SETTINGS_HTML" "$AJAX_JSON" "$RESP_HEADERS"

# Resolve the target module's newest release tag dynamically so weekly runs
# stay accurate if a newer release is published later.
if [ -n "${TARGET_LATEST_TAG:-}" ]; then
    LATEST_TARGET_TAG="$TARGET_LATEST_TAG"
else
    LATEST_TARGET_TAG="$("$SCRIPT_DIR/resolve-freescout-tag.sh" "${TARGET_OWNER}/${TARGET_REPO}")"
fi
EXPECTED_VERSION="${LATEST_TARGET_TAG#v}"
INITIAL_VERSION="${TARGET_INITIAL_TAG#v}"

printf 'Target module: %s/%s (%s -> %s, expected version %s)\n' \
    "$TARGET_OWNER" "$TARGET_REPO" "$TARGET_INITIAL_TAG" "$LATEST_TARGET_TAG" "$EXPECTED_VERSION"

if [ "$EXPECTED_VERSION" = "$INITIAL_VERSION" ]; then
    fail_assertion "Target latest version (${EXPECTED_VERSION}) is not newer than initial tag (${TARGET_INITIAL_TAG})."
fi

# Step 1: Admin login
printf 'Step 1: Logging in as admin...\n'
LOGIN_TOKEN="$(get_csrf_from "login")"
LOGIN_CODE="$(curl -sS --max-time 30 -b "$COOKIE_JAR" -c "$COOKIE_JAR" \
    --data-urlencode "_token=${LOGIN_TOKEN}" \
    --data-urlencode "email=${ADMIN_EMAIL}" \
    --data-urlencode "password=${ADMIN_SECRET}" \
    -D "$RESP_HEADERS" -o /dev/null -w '%{http_code}' \
    "${BASE_URL}/login")"

if [ "$LOGIN_CODE" != "302" ]; then
    fail_assertion "POST /login returned HTTP ${LOGIN_CODE} (expected 302)."
fi
LOGIN_LOC="$(grep -i '^location:' "$RESP_HEADERS" | head -n 1 | tr -d '\r' || true)"
if printf '%s' "$LOGIN_LOC" | grep -qi '/login$'; then
    fail_assertion "Admin login redirected back to /login (${LOGIN_LOC})."
fi

# Step 2: Activate ModuleManager and verify its settings page loads
printf 'Step 2: Activating ModuleManager...\n'
activate_module "modulemanager"

LIST_CODE="$(fetch_page "modules/list" "$PAGE_HTML")"
if [ "$LIST_CODE" != "200" ]; then
    fail_assertion "GET /modules/list after activating modulemanager returned HTTP ${LIST_CODE}."
fi

SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "GET /app-settings/modulemanager returned HTTP ${SETTINGS_CODE} (expected 200)."
fi
if ! grep -qi 'Module Manager' "$SETTINGS_HTML"; then
    fail_assertion "GET /app-settings/modulemanager did not render Module Manager settings page."
fi

# Step 2b: save the GitHub token through the settings form, if one is given.
# The token is sent from a private temp file, never on a command line, and is
# never printed. Failed assertions below name what failed, not the token.
save_token() {
    if [ -z "$IT_TOKEN" ]; then
        printf 'Step 2b: no GITHUB_TOKEN set; running anonymously.\n'
        return 0
    fi
    if ! grep -q 'name="github_token"' "$SETTINGS_HTML"; then
        if [ "$TOKEN_FORM" = "optional" ]; then
            printf 'Step 2b: SKIPPED, this version has no GitHub token form (TOKEN_FORM=optional); running anonymously.\n'
            return 0
        fi
        fail_assertion "The settings page has no GitHub token form (name=\"github_token\"). Set TOKEN_FORM=optional only for releases that predate it."
    fi

    printf 'Step 2b: Saving the GitHub token through the settings form...\n'
    ( umask 077; printf '%s' "$IT_TOKEN" > "$TOKEN_FILE" )
    post_modulemanager "app-settings/modulemanager/github-token" \
        --data-urlencode "github_token@${TOKEN_FILE}"

    SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
    if [ "$SETTINGS_CODE" != "200" ]; then
        fail_assertion "GET /app-settings/modulemanager after saving the token returned HTTP ${SETTINGS_CODE}."
    fi
    check_settings_alerts "save-token" "$SETTINGS_HTML"
    if ! grep -q 'A token is set' "$SETTINGS_HTML"; then
        local field_error token_facts
        field_error="$(python3 - "$SETTINGS_HTML" <<'PY'
import html
import re
import sys

content = open(sys.argv[1], "r", encoding="utf-8", errors="replace").read()
m = re.search(r'id="github_token-error">(.*?)</span>', content, re.S)
print(" ".join(html.unescape(m.group(1)).split()) if m else "no field error shown")
PY
)"
        # Only the shape of the token, never its value.
        token_facts="$(IT_TOKEN="$IT_TOKEN" python3 -c '
import os
t = os.environ["IT_TOKEN"]
print("length %d, printable ASCII without spaces: %s" % (len(t), all(33 <= ord(c) <= 126 for c in t)))
')"
        fail_assertion "The settings page does not show that a token is set after saving it. Page said: ${field_error}. Token: ${token_facts}."
    fi
    if grep -qF -f "$TOKEN_FILE" "$SETTINGS_HTML"; then
        fail_assertion "The GitHub token appears in the settings page HTML."
    fi
    rm -f "$TOKEN_FILE"
    printf 'Verified the page shows a token is set and does not contain it.\n'
}

# Fails if the token is in the FreeScout logs, the server log or the last page.
assert_token_not_leaked() {
    [ -n "$IT_TOKEN" ] || return 0
    ( umask 077; printf '%s' "$IT_TOKEN" > "$TOKEN_FILE" )
    local target
    for target in "$FREESCOUT_DIR"/storage/logs "$WORK_DIR/server.log" "$SETTINGS_HTML" "$PAGE_HTML"; do
        if [ -e "$target" ] && grep -rqF -f "$TOKEN_FILE" "$target" 2>/dev/null; then
            rm -f "$TOKEN_FILE"
            fail_assertion "The GitHub token was found in ${target##*/}."
        fi
    done
    rm -f "$TOKEN_FILE"
    printf 'Verified the GitHub token is not in the FreeScout logs, the server log or the last pages.\n'
}

save_token

# Step 3: Add saved repository at initial older tag
printf 'Step 3: Saving repository %s/%s@%s...\n' "$TARGET_OWNER" "$TARGET_REPO" "$TARGET_INITIAL_TAG"
post_modulemanager "app-settings/modulemanager/repos" \
    --data-urlencode "owner=${TARGET_OWNER}" \
    --data-urlencode "repo=${TARGET_REPO}" \
    --data-urlencode "ref=${TARGET_INITIAL_TAG}" \
    --data-urlencode "label=${TARGET_LABEL}"

SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "GET /app-settings/modulemanager after saving repo returned HTTP ${SETTINGS_CODE}."
fi
check_settings_alerts "add-repo" "$SETTINGS_HTML"

REPO_ID="$(python3 - "$SETTINGS_HTML" "$TARGET_LABEL" <<'PY'
import re
import sys

html = open(sys.argv[1], "r", encoding="utf-8", errors="replace").read()
label = sys.argv[2]
for row in re.findall(r"<tr>(.*?)</tr>", html, re.S):
    if label in row:
        m = re.search(r"repos/([0-9a-f]+)/install", row)
        if m:
            print(m.group(1))
            sys.exit(0)
sys.exit(1)
PY
)" || fail_assertion "Could not find saved repo row '${TARGET_LABEL}' on settings page."

printf 'Saved repo ID: %s\n' "$REPO_ID"

# Step 4: Install the module at older tag
printf 'Step 4: Installing %s@%s...\n' "$TARGET_REPO" "$TARGET_INITIAL_TAG"
post_modulemanager "app-settings/modulemanager/repos/${REPO_ID}/install"

SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "GET /app-settings/modulemanager after install returned HTTP ${SETTINGS_CODE}."
fi
check_settings_alerts "install" "$SETTINGS_HTML"

# Step 5: Activate the installed module
printf 'Step 5: Activating %s...\n' "$TARGET_ALIAS"
activate_module "$TARGET_ALIAS"

LIST_CODE="$(fetch_page "modules/list" "$PAGE_HTML")"
if [ "$LIST_CODE" != "200" ]; then
    fail_assertion "GET /modules/list after activating ${TARGET_ALIAS} returned HTTP ${LIST_CODE}."
fi

# Step 6: Check for updates and assert Update button is shown
printf 'Step 6: Checking for updates...\n'
post_modulemanager "app-settings/modulemanager/repos/${REPO_ID}/check-update"

SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "GET /app-settings/modulemanager after check-update returned HTTP ${SETTINGS_CODE}."
fi
check_settings_alerts "check-update" "$SETTINGS_HTML"

UPDATE_BTN_COUNT="$(grep -c "repos/${REPO_ID}/update\"" "$SETTINGS_HTML" || true)"
if [ "$UPDATE_BTN_COUNT" -ne 1 ]; then
    fail_assertion "Expected Update button count to be 1 after check-update, got ${UPDATE_BTN_COUNT}."
fi
printf 'Verified Update button is present (count=%s).\n' "$UPDATE_BTN_COUNT"

# Step 7: Update the module
# Delete public/modules/<alias> right before updating so the update itself must
# recreate it via freescout:module-install. This catches a skipped post-install
# step even when the old symlink would still have pointed at a valid folder.
PUBLIC_LINK="$FREESCOUT_DIR/public/modules/${TARGET_ALIAS}"
if [ ! -L "$PUBLIC_LINK" ]; then
    fail_assertion "Expected symlink at ${PUBLIC_LINK} before update, but it is missing."
fi
rm -f "$PUBLIC_LINK"
if [ -e "$PUBLIC_LINK" ] || [ -L "$PUBLIC_LINK" ]; then
    fail_assertion "Could not remove ${PUBLIC_LINK} before update."
fi

printf 'Step 7: Updating %s to %s...\n' "$TARGET_ALIAS" "$LATEST_TARGET_TAG"
post_modulemanager "app-settings/modulemanager/repos/${REPO_ID}/update"

SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "GET /app-settings/modulemanager after update returned HTTP ${SETTINGS_CODE}."
fi
check_settings_alerts "update" "$SETTINGS_HTML"

# Verify the public symlink and public asset BEFORE requesting /modules/list:
# FreeScout's ModulesController@list calls App\Module::checkSymlinks(), which
# recreates missing symlinks and would mask a skipped post-install step.
# GET /app-settings/modulemanager (SettingsController@view) does not repair symlinks.
if [ ! -L "$PUBLIC_LINK" ] || [ ! -d "$PUBLIC_LINK" ]; then
    fail_assertion "Expected update to recreate valid symlink at ${PUBLIC_LINK} before /modules/list."
fi

if [ -n "$TARGET_PUBLIC_ASSET" ]; then
    ASSET_PATH="${TARGET_PUBLIC_ASSET#/}"
    ASSET_CODE="$(fetch_page "$ASSET_PATH" "$PAGE_HTML")"
    if [ "$ASSET_CODE" != "200" ]; then
        fail_assertion "GET /${ASSET_PATH} returned HTTP ${ASSET_CODE} before /modules/list (expected 200 via public/modules symlink)."
    fi
fi

LIST_CODE="$(fetch_page "modules/list" "$PAGE_HTML")"
if [ "$LIST_CODE" != "200" ]; then
    fail_assertion "GET /modules/list after update returned HTTP ${LIST_CODE}."
fi

# Step 8: Verify settings page returns 200 and Update button is gone
printf 'Step 8: Checking post-update HTTP responses...\n'
SETTINGS_CODE="$(fetch_page "app-settings/modulemanager" "$SETTINGS_HTML")"
if [ "$SETTINGS_CODE" != "200" ]; then
    fail_assertion "Final GET /app-settings/modulemanager returned HTTP ${SETTINGS_CODE} (expected 200)."
fi
check_settings_alerts "post-update" "$SETTINGS_HTML"

POST_UPDATE_BTN_COUNT="$(grep -c "repos/${REPO_ID}/update\"" "$SETTINGS_HTML" || true)"
if [ "$POST_UPDATE_BTN_COUNT" -ne 0 ]; then
    fail_assertion "Expected Update button count to be 0 after update, got ${POST_UPDATE_BTN_COUNT}."
fi

# Step 9: Verify filesystem, module.json, PHP class loading, active state, symlinks
printf 'Step 9: Running PHP runtime & filesystem verification...\n'
"$PHP_BIN" "$SCRIPT_DIR/verify-module.php" \
    --freescout-dir="$FREESCOUT_DIR" \
    --alias="$TARGET_ALIAS" \
    --expected-version="$EXPECTED_VERSION" \
    --old-version="$INITIAL_VERSION" \
    --name-fragment="$TARGET_NAME_FRAGMENT" \
    --expected-file="$TARGET_EXPECTED_FILE" \
    --check-self="$CHECK_SELF"

assert_token_not_leaked

TEST_FAILED=0
printf 'All integration checks passed.\n'
