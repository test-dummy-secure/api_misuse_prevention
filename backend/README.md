# API Misuse Prevention - Laravel Backend

Laravel 13 API skeleton for authorized gateway discovery, API inventory, classification, and assessment result ingestion.

This directory is owned by the backend workstream. Runtime verification is **not** possible on the current workstation (no Docker, PHP, or Composer), so no claim is made that migrations, tests, or the server have been executed.

## Stack

- PHP `^8.3` (container uses `php:8.4-cli`)
- Laravel `^13.0`
- Laravel Sanctum `^4.3` (API tokens)
- MySQL 8
- Redis (cache/queue) with `predis/predis`
- PHPUnit 12

## Structure

```
app/
  Http/Controllers/API/       API controllers
  Http/Requests/              FormRequest validation
  Http/Resources/             Response serialization (never exposes gateway secrets)
  Http/Middleware/            Internal worker token authentication
  Jobs/                       Queue jobs
  Models/                     Eloquent models
  Services/Analysis/          Metadata-only category suggestions
  Services/Assessment/        Worker result persistence
  Services/Discovery/         APISIX discovery/sync orchestration
  Services/Gateway/           Gateway adapter contract + APISIX adapter
  Services/AuditService.php   Redacted audit trail
bootstrap/app.php             Laravel 13 bootstrap/middleware registration
config/                       app, auth, database, cache, queue, sanctum, services, logging, cors
database/migrations/          All schema tables
database/seeders/             API categories + OWASP 2023 test definitions only
routes/api.php                API contract
tests/Feature/                Real behavior tests (health, auth)
```

## Local / Docker Setup

The compose file is owned by the infra workstream. Assumed services are MySQL, Redis, and this backend image. From a Docker-capable host:

```bash
cp .env.example .env
docker compose -f infra/docker-compose.yml build backend
docker compose -f infra/docker-compose.yml up -d mysql redis backend queue
docker compose -f infra/docker-compose.yml exec backend php artisan key:generate
docker compose -f infra/docker-compose.yml exec backend php artisan migrate --force
docker compose -f infra/docker-compose.yml exec backend php artisan db:seed --force
```

Create the first user through `POST /api/auth/register`. No admin/demo user, project, gateway, API, result, or finding is seeded.

### Queue worker is required

`POST /api/gateway-connections/{id}/sync` creates a `discovery_sync_runs` row and dispatches `SyncGatewayConnection`. It returns immediately with the run id and `pending` status. Discovery runs only when a queue worker processes the job:

```bash
php artisan queue:work redis --queue=default
```

Sync history is available from `GET /api/gateway-connections/{id}/sync-runs`. Without a worker, the run remains pending.

## Environment Notes

- `APP_KEY` is required. Gateway credentials use Laravel's `encrypted:array` cast. Changing/losing `APP_KEY` makes stored credentials unreadable.
- `INTERNAL_WORKER_TOKEN` must be a long random value. The internal endpoint rejects requests when the configured token is empty.
- Gateway credentials are never serialized in API responses. Only `key_hint` (last 4 characters) and `has_credentials` are returned.
- `management_url` may be either `http://apisix:9180` or `http://apisix:9180/apisix/admin`; the adapter normalizes both to the Admin API base.
- `CORS_ALLOWED_ORIGINS` defaults to the local Vue dev origins.

## API Contract

All protected routes use `Authorization: Bearer <token>` from register/login.

| Method | Path | Notes |
|---|---|---|
| GET | `/api/health` | `{status, app, version}` |
| POST | `/api/auth/register` | `{name,email,password,password_confirmation}` -> `{user,token}` |
| POST | `/api/auth/login` | `{email,password}` -> `{user,token}` |
| POST | `/api/auth/logout` | auth, deletes current token |
| GET | `/api/auth/me` | auth, current user |
| GET/POST | `/api/projects` | list/create own projects |
| GET/PUT/DELETE | `/api/projects/{project}` | own projects only |
| GET/POST | `/api/projects/{project}/environments` | nested list/create |
| GET/PUT/DELETE | `/api/environments/{environment}` | own environments only |
| GET/POST | `/api/gateway-connections` | create requires `project_id`, `name`, `management_url`, `api_key` |
| GET/PUT/DELETE | `/api/gateway-connections/{connection}` | secrets masked |
| POST | `/api/gateway-connections/{connection}/test` | `{status,message,latency_ms}` |
| POST | `/api/gateway-connections/{connection}/sync` | `{sync_run_id,status}` HTTP 202 |
| GET | `/api/gateway-connections/{connection}/sync-runs` | last 50 runs |
| GET | `/api/discovered-apis` | filters: `project_id`, `environment_id`, `gateway_connection_id`, `status`, `search`, `per_page`; paginated JSON |
| GET | `/api/discovered-apis/{api}` | detail with categories |
| POST | `/api/discovered-apis/{api}/review` | manual `category_slugs`, `exposure`, `notes` |
| GET | `/api/dashboard/summary` | real DB counts + `latest_activity` |
| POST | `/api/internal/worker/results` | `X-INTERNAL-TOKEN`, worker result contract |

### Pagination shape

`/api/discovered-apis` returns Laravel resource pagination:

```json
{
  "data": [],
  "links": {},
  "meta": {"current_page": 1, "per_page": 25, "total": 0}
}
```

`/api/projects`, `/api/environments`, `/api/gateway-connections`, and `/api/gateway-connections/{id}/sync-runs` return `{ "data": [] }`.

## Gateway Discovery

`ApisixAdapter` is read-only:

- GET `/apisix/admin/routes`, `/services`, `/upstreams`
- `X-API-KEY` header, connect/read timeouts
- `page` / `page_size` pagination
- tolerates APISIX v3 `{total,list}`, legacy `{node:{nodes}}`, and plain lists
- HTTP 401/403 -> authentication error; network failures -> connection error; other non-2xx -> response error
- API keys are never logged

`DiscoveryService`:

- creates/updates `gateway_resources` keyed by `(gateway_connection_id, resource_type, external_id)`
- upserts `discovered_apis` keyed by `(gateway_connection_id, external_route_id)`
- stores checksums and `first_discovered_at`, `last_discovered_at`, `last_updated_at`
- detects new/changed/unchanged/removed routes
- marks missing routes `removed_from_gateway` (no hard deletes)
- treats services/upstreams enrichment failures as warnings while still completing route discovery
- writes audit logs and sync stats

Exposure defaults to `unknown` unless gateway label metadata provides `internal` or `external`.

## Category Analysis

`CategorySuggester` uses only path segments, HTTP methods, plugin names, labels, name, service name, and description. It can return multiple categories with confidence and reasoning, and falls back to `Unknown`. It does not perform traffic inspection or claim categories from unavailable data.

Manual review replaces all category mappings with `source=manual`. Automatic re-sync does not override a manually reviewed API.

## Internal Worker Result Contract

Header: `X-INTERNAL-TOKEN: <INTERNAL_WORKER_TOKEN>`

```json
{
  "assessment_run_id": 1,
  "assessment_api_item_id": 2,
  "security_test_definition_id": 3,
  "test_key": "BOLA_OBJECT_ACCESS",
  "status": "Failed",
  "severity": "High",
  "finding_classification": "Verified Vulnerability",
  "summary": "Example summary",
  "impact": "Example impact",
  "recommendation": "Example remediation",
  "executed_at": "2026-12-03T10:00:00Z",
  "evidence": [
    {
      "type": "http_exchange",
      "request_redacted": {},
      "response_redacted": {},
      "metadata": {},
      "assertions": []
    }
  ]
}
```

Validation requires an existing run and API item, the item must belong to the run, and either `security_test_definition_id` or `test_key` must resolve. Results are upserted per `(assessment_api_item_id, security_test_definition_id)`; evidence is replaced idempotently. Sensitive keys (authorization, cookies, passwords, tokens, secrets, API keys, credentials) are redacted before persistence and audit.

Assessment runs are created through `POST /api/assessment-runs`, require an explicit authorization flag before start, and dispatch worker jobs to Redis. Run actions are available at `/api/assessment-runs/{id}/start`, `/cancel`, and `/retry`. Results are ingested with the worker's API-item identifier so each test and run can be tracked to completion.

Findings can be listed from `GET /api/findings` and status-reviewed through `PATCH /api/findings/{id}/status`. Project reports are generated as JSON or CSV through `POST /api/projects/{id}/reports`, then downloaded from `GET /api/reports/{id}/download`.

## Tests

Tests assert only real behavior:

- `GET /api/health` metadata
- registration validation
- registration creates a user and token
- login with a factory-created user
- wrong-password rejection

Run (not executed on this workstation):

```bash
php artisan test
# or
./vendor/bin/phpunit
```

**Status: unexecuted.** Docker/PHP/Composer are unavailable here, so test and migration results are unverified.

## Known Limitations

- No live APISIX instance was available; adapter response shapes follow documented APISIX v3 plus legacy tolerance and still need verification against the deployed version.
- Queue worker must run for sync jobs. No inline long-running work is done in HTTP requests.
- Assessment test selection currently uses the active test definitions, API methods and available categories; per-API test-profile authoring is still pending.
- Project exports currently support JSON and CSV; PDF, Excel and assessment comparison remain pending.
- Authorization is owner-scoped at the project level; roles/permissions tables exist but RBAC checks are not wired into routes yet.
- Category suggestions are heuristic metadata analysis, not runtime API behavior analysis.
- No seeded demo data, fake counts, or fabricated findings exist anywhere.
