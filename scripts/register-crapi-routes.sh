#!/usr/bin/env bash
# Register the crAPI demo routes in APISIX through the Admin API.
#
# The script is idempotent: it uses stable route IDs with PUT. It prints every
# response and a best-effort verification request. It does NOT assert that the
# routes work end-to-end, because that depends on crAPI being fully healthy.
#
# Requires: bash, curl, docker stack already started (APISIX Admin API reachable).
set -uo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
cd "$ROOT_DIR"

ENV_FILE="${ENV_FILE:-.env}"

load_dotenv() {
  local file="$1" line key value
  [[ -f "$file" ]] || return 0

  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ -z "$line" || "$line" =~ ^[[:space:]]*# ]] && continue
    [[ "$line" != *=* ]] && continue

    key="${line%%=*}"
    value="${line#*=}"
    key="${key#"${key%%[![:space:]]*}"}"
    key="${key%"${key##*[![:space:]]}"}"
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"

    if [[ "$value" == \"*\" && "$value" == *\" ]] || [[ "$value" == \'*\' && "$value" == *\' ]]; then
      value="${value:1:${#value}-2}"
    fi

    # Real environment variables take precedence over .env.
    if printenv "$key" >/dev/null 2>&1; then
      continue
    fi
    export "$key=$value"
  done < "$file"
}

load_dotenv "$ENV_FILE"

ADMIN_BASE="${APISIX_ADMIN_URL:-http://127.0.0.1:${APISIX_ADMIN_PORT:-9180}}"
ADMIN_BASE="${ADMIN_BASE%/}"
GATEWAY_BASE="${APISIX_GATEWAY_URL:-http://127.0.0.1:${APISIX_GATEWAY_PORT:-9080}}"
GATEWAY_BASE="${GATEWAY_BASE%/}"
ADMIN_KEY="${APISIX_ADMIN_KEY:-}"

if ! command -v curl >/dev/null 2>&1; then
  echo "error: curl not found on PATH" >&2
  exit 127
fi

if [[ -z "$ADMIN_KEY" ]]; then
  echo "error: APISIX_ADMIN_KEY is empty. Set it in $ENV_FILE or the environment." >&2
  exit 1
fi

put_route() {
  local id="$1" body="$2"
  echo "PUT ${ADMIN_BASE}/apisix/admin/routes/${id}"
  curl -sS --max-time 15 -X PUT "${ADMIN_BASE}/apisix/admin/routes/${id}" \
    -H "X-API-KEY: ${ADMIN_KEY}" \
    -H "Content-Type: application/json" \
    --data-binary "$body" \
    -w '\nHTTP %{http_code}\n' || echo "curl failed for route '${id}'"
  echo
}

put_route "crapi-health" "$(cat <<'JSON'
{
  "name": "crapi-health",
  "desc": "crAPI web health endpoint exposed through APISIX (local dev)",
  "uri": "/health",
  "methods": ["GET"],
  "plugins": {
    "limit-req": {
      "rate": 10,
      "burst": 5,
      "key_type": "var",
      "key": "remote_addr",
      "rejected_code": 429
    }
  },
  "upstream": {
    "type": "roundrobin",
    "scheme": "http",
    "pass_host": "node",
    "nodes": { "crapi-web:80": 1 }
  },
  "labels": {
    "env": "local",
    "source": "crapi",
    "project": "api-misuse-prevention"
  },
  "status": 1
}
JSON
)"

put_route "crapi-identity" "$(cat <<'JSON'
{
  "name": "crapi-identity",
  "desc": "crAPI identity service (prefix preserved)",
  "uri": "/identity/*",
  "upstream": {
    "type": "roundrobin",
    "scheme": "http",
    "pass_host": "node",
    "nodes": { "crapi-identity:8080": 1 }
  },
  "labels": {
    "env": "local",
    "source": "crapi",
    "project": "api-misuse-prevention"
  },
  "status": 1
}
JSON
)"

put_route "crapi-community" "$(cat <<'JSON'
{
  "name": "crapi-community",
  "desc": "crAPI community service (prefix preserved)",
  "uri": "/community/*",
  "upstream": {
    "type": "roundrobin",
    "scheme": "http",
    "pass_host": "node",
    "nodes": { "crapi-community:8087": 1 }
  },
  "labels": {
    "env": "local",
    "source": "crapi",
    "project": "api-misuse-prevention"
  },
  "status": 1
}
JSON
)"

put_route "crapi-workshop" "$(cat <<'JSON'
{
  "name": "crapi-workshop",
  "desc": "crAPI workshop service (prefix preserved)",
  "uri": "/workshop/*",
  "upstream": {
    "type": "roundrobin",
    "scheme": "http",
    "pass_host": "node",
    "nodes": { "crapi-workshop:8000": 1 }
  },
  "labels": {
    "env": "local",
    "source": "crapi",
    "project": "api-misuse-prevention"
  },
  "status": 1
}
JSON
)"

echo "Best-effort verification: GET ${GATEWAY_BASE}/health through APISIX"
echo "(a 200 depends on crapi-web being healthy; this script does not assert it)"
curl -sS -i --max-time 10 "${GATEWAY_BASE}/health" || echo "verification request failed (gateway or upstream not ready)"
echo
echo "Route registration requests complete. Inspect the HTTP codes above."
