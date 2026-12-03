# Project Progress

## Runtime status

Docker Desktop 4.101.0 and WSL 2 are installed and the Linux Docker engine is
responding. On 2026-12-03, the full Compose stack built and started with the
platform database hosted by XAMPP MariaDB. The etcd health check, APISIX Admin
API, crAPI web, backend, frontend and APISIX `/health` route were verified.
Laravel reports all 23 migrations applied; the database remains in XAMPP.
The browser served the platform authentication UI. The Python worker suite
passed all 29 tests against the rebuilt worker image.

## Implemented

- Laravel authentication, project, environment, gateway and discovered API APIs.
- Vue application shell, authentication, projects, gateway connections and API inventory views.
- APISIX route/service/upstream discovery with normalization and synchronization history.
- Automatic API category suggestions and manual discovery review support.
- Python worker contracts, safety validation, redaction and modular test runners.
- Python worker container image and build context.
- Local bootstrap secret generation and database seeding.
- Assessment run creation, authorization, Redis dispatch, cancellation and retry APIs.
- Worker result ingestion with evidence, findings and per-item/per-run completion state.
- Finding listing and status review APIs.
- JSON and CSV project report generation from real project and assessment records.
- Assessment and findings navigation in the Vue application.
- XAMPP MySQL connection, schema migrations and seeders.
- Docker-backed startup with etcd data-volume permissions initialized for the
  pinned Bitnami daemon UID.
- APISIX route registration for crAPI health, identity, community and workshop.

## Remaining work

- Test account registration/login and authenticated UI workflows.
- Verify gateway synchronization, API discovery, assessment dispatch, worker
  result ingestion, finding review and reports end-to-end.
- Add and run backend/frontend automated suites; the repository currently has
  no PHP or frontend test files.
- Add PDF and spreadsheet exports.
- Add a direct assessment-run detail view and API-level findings view.

## Next commands

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1
docker compose --env-file .env -f infra/docker-compose.yml exec -T backend php artisan migrate --seed --force
docker compose --env-file .env -f infra/docker-compose.yml exec -T backend php artisan test
docker compose --env-file .env -f infra/docker-compose.yml exec -T frontend npm run build
docker compose --env-file .env -f infra/docker-compose.yml run --rm worker python -m unittest discover -s tests
```
