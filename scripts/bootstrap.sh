#!/usr/bin/env bash
# One-command local bootstrap for the API misuse prevention platform.
#
# Steps: create shared network -> create .env if missing -> start the stack ->
# wait for health -> register crAPI routes in APISIX -> run migrations.
#
# This script only reports what it observes. It cannot prove the full platform
# works end-to-end; see README.md for the manual verification checklist.
set -uo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
cd "$ROOT_DIR"

ENV_FILE="${ENV_FILE:-.env}"
WAIT_TIMEOUT="${WAIT_TIMEOUT:-600}"
COMPOSE_FILE="infra/docker-compose.yml"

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

    if printenv "$key" >/dev/null 2>&1; then
      continue
    fi
    export "$key=$value"
  done < "$file"
}

compose() {
  docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" --compatibility "$@"
}

set_local_env_value() {
  local key="$1" value="$2" tmp
  tmp="$(mktemp)"
  awk -v key="$key" -v value="$value" '
    BEGIN { found = 0 }
    index($0, key "=") == 1 { print key "=" value; found = 1; next }
    { print }
    END { if (!found) print key "=" value }
  ' "$ENV_FILE" > "$tmp"
  cat "$tmp" > "$ENV_FILE"
  rm -f "$tmp"
  export "$key=$value"
}

random_hex() {
  openssl rand -hex 32
}

fail() {
  echo "ERROR: $*" >&2
  echo "--- compose status ---" >&2
  compose ps >&2 || true
  exit 1
}

wait_container() {
  local service="$1" deadline status cid
  deadline=$((SECONDS + WAIT_TIMEOUT))
  printf 'Waiting for container %s' "$service"

  while ((SECONDS < deadline)); do
    cid="$(compose ps -q "$service" 2>/dev/null | tr -d '\r' || true)"
    if [[ -n "$cid" ]]; then
      status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$cid" 2>/dev/null || true)"
      if [[ "$status" == "healthy" || "$status" == "running" ]]; then
        printf ' %s\n' "$status"
        return 0
      fi
    fi
    printf '.'
    sleep 5
  done

  printf '\n'
  echo "Timed out waiting for container '$service' (last status: ${status:-missing})" >&2
  return 1
}

wait_http() {
  local label="$1" url="$2" expect="$3" api_key="${4:-}" deadline code=""
  deadline=$((SECONDS + WAIT_TIMEOUT))
  printf 'Waiting for %s' "$label"

  while ((SECONDS < deadline)); do
    if [[ -n "$api_key" ]]; then
      code="$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' -H "X-API-KEY: ${api_key}" "$url" 2>/dev/null || true)"
    else
      code="$(curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "$url" 2>/dev/null || true)"
    fi

    if [[ "$expect" == "200" && "$code" == "200" ]]; then
      printf ' ready (HTTP %s)\n' "$code"
      return 0
    fi

    # "any" means the TCP/HTTP endpoint answered with a non-5xx status. This is
    # a liveness check for apps whose exact health path is component-defined.
    # "000" is curl's connection-failure sentinel and must not count as ready.
    if [[ "$expect" == "any" && "$code" != "000" && "$code" =~ ^[0-9]+$ && "$code" -lt 500 ]]; then
      printf ' ready (HTTP %s)\n' "$code"
      return 0
    fi

    printf '.'
    sleep 5
  done

  printf '\n'
  echo "Timed out waiting for $label (last HTTP code: ${code:-none})" >&2
  return 1
}

if ! command -v docker >/dev/null 2>&1; then
  echo "error: docker CLI not found on PATH" >&2
  exit 127
fi
if ! docker compose version >/dev/null 2>&1; then
  echo "error: Docker Compose v2 is required (docker compose)" >&2
  exit 1
fi
if ! command -v curl >/dev/null 2>&1; then
  echo "error: curl not found on PATH" >&2
  exit 127
fi

if [[ ! -f "$ENV_FILE" ]]; then
  echo "==> Creating $ENV_FILE from .env.example"
  cp .env.example "$ENV_FILE"
fi

load_dotenv "$ENV_FILE"

if [[ -z "${MYSQL_PASSWORD:-}" || "${MYSQL_PASSWORD}" =~ replace-me|change-me ]]; then
  fail "Set MYSQL_PASSWORD in $ENV_FILE and create the matching XAMPP MySQL user before bootstrap."
fi

for key in APISIX_ADMIN_KEY APISIX_VIEWER_KEY MYSQL_ROOT_PASSWORD INTERNAL_WORKER_TOKEN; do
  value="${!key:-}"
  if [[ -z "$value" || "$value" =~ replace-me|change-me ]]; then
    set_local_env_value "$key" "$(random_hex)"
  fi
done

if [[ -z "${APP_KEY:-}" ]]; then
  set_local_env_value APP_KEY "base64:$(openssl rand -base64 32 | tr -d '\r\n')"
fi

if grep -Eq 'replace-me|change-me' "$ENV_FILE" 2>/dev/null; then
  echo "WARNING: $ENV_FILE still contains replace-me/change-me placeholders." >&2
  echo "         Replace APISIX_*_KEY, DB passwords, and INTERNAL_WORKER_TOKEN." >&2
fi
if grep -Eq '^APP_KEY=([[:space:]]|\r)*$' "$ENV_FILE" 2>/dev/null; then
  echo "WARNING: APP_KEY is empty. Run 'php artisan key:generate' in the backend" >&2
  echo "         before using encrypted settings or authenticated sessions." >&2
fi

echo "==> Ensuring shared Docker network"
ENV_FILE="$ENV_FILE" bash "$SCRIPT_DIR/create-network.sh" || fail "could not create the Docker network"

if [[ "${DB_HOST:-host.docker.internal}" == "host.docker.internal" ]] &&
   ! timeout 2 bash -c "</dev/tcp/127.0.0.1/${DB_PORT:-3306}" 2>/dev/null; then
  fail "MySQL is not listening on 127.0.0.1:${DB_PORT:-3306}. Start XAMPP MySQL before bootstrap."
fi

echo "==> Starting stack (build + pull; this can take a while)"
compose up -d --build || fail "docker compose up failed"

echo "==> Waiting for services"
wait_container redis || fail "Redis did not become ready"
wait_http "APISIX Admin API" "http://127.0.0.1:${APISIX_ADMIN_PORT:-9180}/apisix/admin/routes?page=1&page_size=10" "200" "${APISIX_ADMIN_KEY:-}" \
  || fail "APISIX Admin API did not become ready"
wait_http "crAPI web health" "http://127.0.0.1:${CRAPI_WEB_PORT:-8888}/health" "200" \
  || fail "crAPI web did not become healthy"
wait_http "Backend HTTP" "http://127.0.0.1:${BACKEND_PORT:-8000}/up" "any" \
  || fail "backend did not start listening on port ${BACKEND_PORT:-8000}"

echo "==> Registering crAPI routes in APISIX"
if ! ENV_FILE="$ENV_FILE" bash "$SCRIPT_DIR/register-crapi-routes.sh"; then
  echo "WARNING: route registration returned non-zero; inspect the output above." >&2
fi

echo "==> Running database migrations"
compose exec -T backend php artisan migrate --seed --force || fail "database migrations or seeders failed"

cat <<EOF

Bootstrap steps completed.

Next steps (manual):
  1. Frontend:        http://127.0.0.1:${FRONTEND_PORT:-5173}
  2. Backend API:     http://127.0.0.1:${BACKEND_PORT:-8000}
  3. Gateway health:  http://127.0.0.1:${APISIX_GATEWAY_PORT:-9080}/health
  4. APISIX Admin:    http://127.0.0.1:${APISIX_ADMIN_PORT:-9180}/apisix/admin/routes
  5. crAPI direct:    http://127.0.0.1:${CRAPI_WEB_PORT:-8888}
  6. MailHog UI:      http://127.0.0.1:${MAILHOG_UI_PORT:-8025}

Inspect logs with:
  docker compose --env-file ${ENV_FILE} -f ${COMPOSE_FILE} --compatibility logs -f

Runtime verification is NOT complete: confirm endpoints in a browser/curl and
record results. See README.md and docs/DEVELOPMENT_SETUP.md.
EOF
