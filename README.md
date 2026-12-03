# API Misuse Prevention Platform

Local-first platform for discovering APIs through Apache APISIX, assessing them
with controlled security tests, and producing project reports. The repository
contains the Laravel API, Vue frontend, Python security worker, infrastructure,
and an isolated OWASP crAPI target stack.

> **Runtime verification: NOT RUN.**
>
> The current workstation has no Docker Engine/Compose, no WSL distribution, and
> no PHP/Composer/Python runtime. No container was started, no migration was
> executed, and no endpoint below was verified. Every runtime claim in this
> repository must be treated as a plan until it is exercised on a Docker-capable
> host and the result is recorded.

## Documentation

| Document | Purpose |
|---|---|
| [Project overview](docs/PROJECT_OVERVIEW.md) | Scope, stack, and explicit non-goals |
| [Architecture](docs/ARCHITECTURE.md) | Components, data flows, trust boundaries |
| [Database design](docs/DATABASE_DESIGN.md) | Schema, constraints, history |
| [APISIX integration](docs/APISIX_INTEGRATION.md) | Admin API usage and discovery normalization |
| [API discovery design](docs/API_DISCOVERY_DESIGN.md) | Discovery and categorization flow |
| [Security testing design](docs/SECURITY_TESTING_DESIGN.md) | Test execution and evidence model |
| [Reporting design](docs/REPORTING_DESIGN.md) | Report generation and comparison |
| [Development setup](docs/DEVELOPMENT_SETUP.md) | Planned local workflow and blockers |
| [Implementation plan](docs/IMPLEMENTATION_PLAN.md) | Milestones and sequencing |
| [Project progress](docs/PROJECT_PROGRESS.md) | Current status notes |

## Stack at a glance

```text
Browser -> Vue frontend -> Laravel API -> MySQL (system of record)
                                |-----> Redis (cache/queues/sessions)
                                |-----> Laravel queue worker
                                |-----> Python security worker
                                |-----> APISIX Admin API (read-only key)
APISIX gateway (9080) -> crAPI services on the shared Docker network
```

All services join one external bridge network (`NETWORK_NAME`, default
`api-discovery`). APISIX resolves crAPI by Compose service name, so no crAPI
backend port needs to be published.

## Prerequisites

- Docker Engine 24+ with Compose v2 (`docker compose`), or Docker Desktop.
- Linux containers, at least 8 GB RAM recommended for APISIX + crAPI + platform
  services, and about 10 GB free disk for images/volumes.
- `bash` + `curl` (Git Bash or WSL) **or** Windows PowerShell 5.1+ with
  `curl.exe`.
- Component Dockerfiles, owned by their respective components:
  - `backend/Dockerfile` (PHP, expected to serve on port 8000)
  - `frontend/Dockerfile` (Vue dev/static server, expected on port 5173)
  - `security-worker/Dockerfile` (Python worker)
- These host ports free (published on loopback only):
  `9080`, `9180`, `8000`, `5173`, `8888`, `8025`, `3306`, `6379`.

## Quick start

1. Create the local env file and replace the placeholders:

   ```bash
   cp .env.example .env
   # edit APISIX_ADMIN_KEY, APISIX_VIEWER_KEY, APP_KEY,
   # MYSQL_PASSWORD, MYSQL_ROOT_PASSWORD, INTERNAL_WORKER_TOKEN
   ```

   On PowerShell:

   ```powershell
   Copy-Item .env.example .env
   notepad .env
   ```

2. Start everything with the bootstrap script:

   ```bash
   bash scripts/bootstrap.sh
   ```

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1
   ```

The bootstrap:

- creates the external `NETWORK_NAME` bridge network if missing;
- creates `.env` from `.env.example` only if it does not exist;
- runs `docker compose ... --compatibility up -d --build`;
- waits for MySQL, Redis, the APISIX Admin API, crAPI web, and the backend;
- registers the crAPI routes in APISIX;
- runs `php artisan migrate --force` in the backend container;
- prints next steps and a manual verification reminder.

It does **not** assert end-to-end success and does not replace the checklist
below.

### Manual startup

```bash
bash scripts/create-network.sh
docker compose --env-file .env -f infra/docker-compose.yml --compatibility up -d --build
bash scripts/register-crapi-routes.sh
docker compose --env-file .env -f infra/docker-compose.yml --compatibility exec -T backend php artisan migrate --force
```

`--compatibility` is retained because the official crAPI compose requires
`docker compose -f docker-compose.yml --compatibility up -d`.

## Local endpoints

| URL | Service | Exposure |
|---|---|---|
| http://127.0.0.1:9080 | APISIX HTTP gateway | Loopback only |
| http://127.0.0.1:9180 | APISIX Admin API (`X-API-KEY`) | Loopback only |
| http://127.0.0.1:8000 | Laravel backend | Loopback only |
| http://127.0.0.1:5173 | Vue frontend | Loopback only |
| http://127.0.0.1:8888 | crAPI web (direct) | Loopback only |
| http://127.0.0.1:8025 | MailHog UI | Loopback only |
| 127.0.0.1:3306 | MySQL (developer tooling) | Loopback only |
| 127.0.0.1:6379 | Redis (developer tooling, no auth) | Loopback only |

etcd, the security worker, the queue worker, and all crAPI backend service
ports are container-internal. Nothing is bound to `0.0.0.0` on the host.

## APISIX routes

`scripts/register-crapi-routes.*` performs idempotent `PUT` calls with stable IDs:

| Route ID | Path | Upstream |
|---|---|---|
| `crapi-health` | `GET /health` | `crapi-web:80` (with `limit-req`: 10 r/s, burst 5) |
| `crapi-identity` | `/identity/*` | `crapi-identity:8080` |
| `crapi-community` | `/community/*` | `crapi-community:8087` |
| `crapi-workshop` | `/workshop/*` | `crapi-workshop:8000` |

Prefixes are preserved, matching crAPI web's own nginx behavior. Labels are
`env=local`, `source=crapi`, `project=api-misuse-prevention`. The script prints
Admin API responses and a best-effort `GET /health` through APISIX; it does not
claim success when the upstream is still starting.

## Configuration and secrets

`.env.example` contains local-only placeholders only. In particular:

- `APISIX_ADMIN_KEY` is used by provisioning scripts; `APISIX_VIEWER_KEY` is the
  read-only key injected into the Laravel backend for discovery.
- `APP_KEY` is intentionally empty until generated. Run
  `docker compose --env-file .env -f infra/docker-compose.yml exec -T backend php artisan key:generate`
  or paste a base64-encoded 32-byte key.
- MySQL/Redis credentials and `INTERNAL_WORKER_TOKEN` are throwaway local values
  and must be replaced before any shared use.
- crAPI's internal credentials are the upstream demo values. They are not
  platform credentials and must never be reused.
- `.env` and generated keys/certificates are git-ignored.

## crAPI signing key

`infra/crapi/keys/jwks.json` was fetched from the official OWASP crAPI
repository on 2026-12-03 and is mounted at `/app/keys` for `crapi-identity`, as
in the upstream compose. It includes private test material by design. Use it only
for this isolated local target. See
[infra/crapi/keys/README.md](infra/crapi/keys/README.md).

## Verification checklist (NOT RUN)

Run these on a Docker-capable host and record actual output:

```bash
docker compose --env-file .env -f infra/docker-compose.yml --compatibility ps

curl -i http://127.0.0.1:9180/apisix/admin/routes?page=1&page_size=10 \
  -H "X-API-KEY: $APISIX_ADMIN_KEY"

curl -i http://127.0.0.1:9080/health
curl -i http://127.0.0.1:9080/identity/health
curl -i http://127.0.0.1:9080/community/health
curl -i http://127.0.0.1:9080/workshop/health

curl -i http://127.0.0.1:8888/health
curl -i http://127.0.0.1:8000/up
```

Expected, but not verified here: APISIX Admin API returns `{total, list}`, the
gateway `/health` reaches `crapi-web`, and the Laravel health endpoint answers.
If any check fails, inspect `docker compose ... logs` before changing code.

## Troubleshooting

- **`network api-discovery not found`** — run `bash scripts/create-network.sh`, or
  let `bootstrap` create it.
- **Compose complains about `APISIX_ADMIN_KEY` / `APISIX_VIEWER_KEY`** — `.env`
  is missing or not passed. Always use `--env-file .env` from the repo root.
- **Port already in use** — change the relevant `*_PORT` in `.env`; all mappings
  are loopback-only.
- **crAPI takes several minutes** — identity/community/workshop healthchecks can
  be slow on first start. Increase `WAIT_TIMEOUT` (bash) or `-WaitTimeout`
  (PowerShell).
- **Frontend unreachable on 5173** — the frontend image may serve static nginx on
  port 80 instead. Update the container-side port in
  `infra/docker-compose.yml`.
- **Windows blocks the bootstrap script** — use
  `powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1`.
- **No Docker/WSL** — runtime verification is impossible on this workstation;
  see [docs/DEVELOPMENT_SETUP.md](docs/DEVELOPMENT_SETUP.md).

## Security boundaries

- Management interfaces (APISIX Admin, MySQL, Redis) are loopback-only.
- etcd and the worker/queue services are never published.
- Only the viewer key is given to the backend; the admin key stays with
  provisioning scripts.
- crAPI is an intentionally vulnerable target and must remain isolated, local,
  and out of any public network.
- No active testing module may run against a target that is not explicitly
  allowlisted and approved.
- Logs/evidence must redact secrets; `.env`, keys, and reports are ignored.

## Known uncertainties

- `backend/`, `frontend/`, and `security-worker/` are owned by other components
  and currently contain no Dockerfiles. The compose build will fail until they
  exist, and their container listen ports (8000/5173) are assumptions.
- APISIX route payloads use the v3 Admin API shape and stable `PUT` IDs; they
  have not been exercised against a running 3.21.0 container.
- crAPI images follow upstream `${VERSION:-latest}`; `latest` can drift.
- Resource limits use Compose `deploy.resources` with `--compatibility`, matching
  upstream crAPI guidance, but have not been validated on this host.
