# Project Progress

## Runtime status

This workstation does not have PHP, Composer, Node.js/npm, Python or Docker
available on PATH. The repository has not been runtime-verified. Docker startup,
migrations, endpoint checks and Vue builds remain required on a Docker-capable host.

## Implemented

- Laravel authentication, project, environment, gateway and discovered API APIs.
- Vue application shell, authentication, projects, gateway connections and API inventory views.
- APISIX route/service/upstream discovery with normalization and synchronization history.
- Automatic API category suggestions and manual discovery review support.
- Python worker contracts, safety validation, redaction and modular test runners.
- Assessment run creation, authorization, Redis dispatch, cancellation and retry APIs.
- Worker result ingestion with evidence, findings and per-item/per-run completion state.
- Finding listing and status review APIs.
- JSON and CSV project report generation from real project and assessment records.
- Assessment and findings navigation in the Vue application.

## Remaining work

- Exercise migrations and seeders against MySQL.
- Run APISIX/crAPI bootstrapping and register the crAPI routes.
- Verify gateway synchronization through the real Admin API.
- Run and verify Redis-dispatched worker jobs end-to-end.
- Add PDF and spreadsheet exports.
- Add a direct assessment-run detail view and API-level findings view.
- Implement automated PHP/Python/Vue test suites.
- Record Docker-backed verification results in this document.

## Next commands

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1
docker compose --env-file .env -f infra/docker-compose.yml exec -T backend php artisan migrate --seed --force
docker compose --env-file .env -f infra/docker-compose.yml exec -T backend php artisan test
docker compose --env-file .env -f infra/docker-compose.yml exec -T frontend npm run build
docker compose --env-file .env -f infra/docker-compose.yml exec -T worker python -m pytest
```
