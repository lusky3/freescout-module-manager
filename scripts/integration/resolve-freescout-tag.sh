#!/usr/bin/env bash
# Resolves the newest GitHub release tag for a repository (default:
# freescout-help-desk/freescout) using GITHUB_TOKEN / GH_TOKEN when available.
# Distinguishes GitHub or network outages (exit 75) from other errors.
set -euo pipefail

REPO="${1:-freescout-help-desk/freescout}"
TOKEN="${GITHUB_TOKEN:-${GH_TOKEN:-}}"

log_infra_error() {
    local msg="$1"
    printf '[INFRA/GITHUB] %s\n' "$msg" >&2
    if [ "${GITHUB_ACTIONS:-}" = "true" ]; then
        printf '::error title=GitHub/Network Outage::[INFRA/GITHUB] %s\n' "$msg" >&2
    fi
}

TMP_DIR="$(mktemp -d)"
cleanup() {
    rm -rf "$TMP_DIR"
}
trap cleanup EXIT

HEADERS_FILE="$TMP_DIR/response.headers"
BODY_FILE="$TMP_DIR/response.json"
CURL_CFG="$TMP_DIR/curl.cfg"
chmod 700 "$TMP_DIR"

{
    printf 'header = "Accept: application/vnd.github+json"\n'
    printf 'header = "User-Agent: freescout-module-manager-integration-ci"\n'
    printf 'header = "X-GitHub-Api-Version: 2022-11-28"\n'
    if [ -n "$TOKEN" ]; then
        printf 'header = "Authorization: Bearer %s"\n' "$TOKEN"
    fi
} > "$CURL_CFG"
chmod 600 "$CURL_CFG"

URL="https://api.github.com/repos/${REPO}/releases/latest"

set +e
HTTP_CODE="$(curl -sS --connect-timeout 15 --max-time 30 \
    -K "$CURL_CFG" \
    -D "$HEADERS_FILE" \
    -o "$BODY_FILE" \
    -w '%{http_code}' \
    "$URL")"
CURL_EXIT=$?
set -e

if [ "$CURL_EXIT" -ne 0 ]; then
    log_infra_error "Network error querying ${URL} (curl exit ${CURL_EXIT})."
    exit 75
fi

RATE_REMAINING="$(grep -i '^x-ratelimit-remaining:' "$HEADERS_FILE" 2>/dev/null | head -n 1 | awk -F': ' '{print $2}' | tr -d '\r' || true)"

if [ "$HTTP_CODE" = "401" ]; then
    # A rejected token is a failure of the setup, not an outage.
    printf '[ASSERTION FAILED] GitHub rejected the token (HTTP 401) for %s.\n' "$REPO" >&2
    exit 1
fi

if [ "$HTTP_CODE" = "403" ] || [ "$HTTP_CODE" = "429" ]; then
    log_infra_error "GitHub API returned HTTP ${HTTP_CODE} for ${REPO} (x-ratelimit-remaining: ${RATE_REMAINING:-unknown})."
    exit 75
fi

if [ "$HTTP_CODE" -ge 500 ] 2>/dev/null; then
    log_infra_error "GitHub API outage: HTTP ${HTTP_CODE} for ${REPO}."
    exit 75
fi

if [ "$HTTP_CODE" != "200" ]; then
    log_infra_error "Unexpected GitHub API HTTP ${HTTP_CODE} for ${REPO}."
    exit 75
fi

TAG="$(python3 - "$BODY_FILE" <<'PY'
import json
import sys

with open(sys.argv[1], "r", encoding="utf-8") as fh:
    data = json.load(fh)

tag = data.get("tag_name")
if isinstance(tag, str):
    print(tag.strip())
PY
)"

if [ -z "$TAG" ]; then
    log_infra_error "GitHub API response for ${REPO} did not include a valid tag_name."
    exit 75
fi

if ! [[ "$TAG" =~ ^[0-9A-Za-z._-]+$ ]]; then
    printf '[ASSERTION FAILED] Resolved tag "%s" for %s has an unexpected format.\n' "$TAG" "$REPO" >&2
    exit 1
fi

printf '%s\n' "$TAG"
