# API Misuse Prevention Platform

Local-first platform for discovering APIs through Apache APISIX, assessing them
with controlled security tests, and producing project reports. The repository
contains the Laravel API, Vue frontend, Python security worker, infrastructure,
and an isolated OWASP crAPI target stack.

> **Local runtime verified; feature-level end-to-end testing remains.** The
> current workstation builds and starts the Docker stack with XAMPP MariaDB.
> Frontend, backend, crAPI, APISIX, and registered gateway health routes have
> returned HTTP 200. Authentication, API discovery, assessment execution, and
> report workflows still need a signed-in user test.

## Documentation

| Document | Purpose |
|---|---|
| [Project overview](docs/PROJECT_OVERVIEW.md) | Scope, stack, and explicit non-goals |
| [Architecture](docs/ARCHITECTURE.md) | Components, data flows, trust boundaries |
| [Database design](docs/DATABASE_DESIGN.md) | Schema, constraints, history |
| [Gateway integration design](docs/GATEWAY_INTEGRATION_DESIGN.md) | Adapter contract and all-gateway capability matrix |
| [API discovery design](docs/API_DISCOVERY_DESIGN.md) | Discovery and normalization flow |
| [API classification design](docs/API_CLASSIFICATION_DESIGN.md) | Category suggestion, confidence, manual review |
| [APISIX integration](docs/APISIX_INTEGRATION.md) | APISIX Admin API usage and normalization |
| [Security assessment design](docs/SECURITY_ASSESSMENT_DESIGN.md) | Modes, planning, orchestration, safety controls |
| [Security testing design](docs/SECURITY_TESTING_DESIGN.md) | Worker contracts and module behavior |
| [Risk analysis design](docs/RISK_ANALYSIS_DESIGN.md) | Transparent risk scoring and confidence model |
| [Reporting design](docs/REPORTING_DESIGN.md) | Report generation and coverage rules |
| [Development setup](docs/DEVELOPMENT_SETUP.md) | Local XAMPP/Docker workflow and verification |
| [Implementation plan](docs/IMPLEMENTATION_PLAN.md) | Milestones and sequencing |
| [Project progress](docs/PROJECT_PROGRESS.md) | Current status and requirement gap audit |

## Stack at a glance

```text
Browser -> Vue frontend -> Laravel API -> XAMPP MySQL (system of record)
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
- XAMPP MySQL/MariaDB listening on port 3306 for the platform database.
- Linux containers, at least 8 GB RAM recommended for APISIX + crAPI + platform
  services, and about 10 GB free disk for images/volumes.
- `bash` + `curl` (Git Bash or WSL) **or** Windows PowerShell 5.1+ with
  `curl.exe`.
- Component Dockerfiles, owned by their respective components:
  - `backend/Dockerfile` (PHP, expected to serve on port 8000)
  - `frontend/Dockerfile` (Vue dev/static server, expected on port 5173)
  - `security-worker/Dockerfile` (Python worker)
- XAMPP must own host port `3306`. These other host ports must be free
  (published on loopback only): `9080`, `9180`, `8000`, `5173`, `8888`,
  `8025`, and `6379`. The optional Docker MySQL service uses port `3307`.

## Quick start

1. Start MySQL in the XAMPP Control Panel. Copy `.env.example` to `.env`, set
   `MYSQL_PASSWORD` to a local password, and create the database/user specified
   by `MYSQL_DATABASE` and `MYSQL_USER` in XAMPP. The bootstrap generates the
   remaining local secrets and application key:

   ```bash
   cp .env.example .env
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
- creates `.env` from `.env.example` only if it does not exist and replaces
  untouched application secrets with cryptographically random values; it
  requires `MYSQL_PASSWORD` to stay fixed so the XAMPP account and app remain
  synchronized;
- uses XAMPP MySQL for the platform database and the `chatbot` profile required
  by the bundled crAPI web container;
- runs `docker compose ... --compatibility up -d --build`;
- waits for Redis, the APISIX Admin API, crAPI web, and the backend;
- registers the crAPI routes in APISIX;
- runs migrations and seeders in the backend container;
- prints next steps and a manual verification reminder.

It does **not** assert end-to-end success and does not replace the checklist
below.

### Manual startup

```bash
bash scripts/create-network.sh
docker compose --env-file .env -f infra/docker-compose.yml --compatibility up -d --build
bash scripts/register-crapi-routes.sh
docker compose --env-file .env -f infra/docker-compose.yml --compatibility exec -T backend php artisan migrate --seed --force
```

`--compatibility` is retained because the official crAPI compose requires
`docker compose -f docker-compose.yml --compatibility up -d`.
The `.env` file enables the `chatbot` profile because crAPI web's Nginx config
resolves the chatbot upstream at startup, even when the chatbot feature is not
used. Start XAMPP MySQL before bootstrapping; the optional Docker MySQL profile
is separate.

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

- **`network api-discovery not found`** â€” run `bash scripts/create-network.sh`, or
  let `bootstrap` create it.
- **Compose complains about `APISIX_ADMIN_KEY` / `APISIX_VIEWER_KEY`** â€” `.env`
  is missing or not passed. Always use `--env-file .env` from the repo root.
- **Port already in use** â€” change the relevant `*_PORT` in `.env`; all mappings
  are loopback-only.
- **crAPI takes several minutes** â€” identity/community/workshop healthchecks can
  be slow on first start. Increase `WAIT_TIMEOUT` (bash) or `-WaitTimeout`
  (PowerShell).
- **Frontend unreachable on 5173** â€” the frontend image may serve static nginx on
  port 80 instead. Update the container-side port in
  `infra/docker-compose.yml`.
- **Windows blocks the bootstrap script** â€” use
  `powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1`.
- **Docker Desktop does not start** â€” ensure WSL 2 and Windows virtualization
  are enabled, reboot if Windows requests it, and see
  [docs/DEVELOPMENT_SETUP.md](docs/DEVELOPMENT_SETUP.md).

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

- Container service readiness and the full crAPI/APISIX flow still require
  runtime validation on this workstation.
- APISIX route payloads use the v3 Admin API shape and stable `PUT` IDs; they
  have not been exercised against a running 3.21.0 container.
- crAPI images follow upstream `${VERSION:-latest}`; `latest` can drift.
- Resource limits use Compose `deploy.resources` with `--compatibility`, matching
  upstream crAPI guidance, but have not been validated on this host.

