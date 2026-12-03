# Development Setup

## Requirements

- Windows 11 with hardware virtualization enabled.
- Docker Desktop using the WSL 2 backend; WSL 2 must be installed and initialized.
- XAMPP with MySQL/MariaDB enabled for the platform database.
- At least 8 GB RAM is recommended; the complete APISIX + crAPI stack may be constrained on machines below this.
- Several GB of free disk space for container images and database volumes.

PHP, Composer, Node, Python and Redis run inside the Compose services. The Laravel backend connects to XAMPP MySQL on the Windows host; crAPI continues to use its own isolated PostgreSQL and MongoDB containers. Docker Desktop is required for the current local APISIX/crAPI/Redis/worker stack. XAMPP MySQL is the default system of record; Docker MySQL is optional (`--profile docker-db`, host port 3307) and should not run when XAMPP owns 3306.

## First run on Windows

1. Start Docker Desktop and wait for its engine to become ready.
2. Start **MySQL** in the XAMPP Control Panel and make sure it listens on port 3306.
3. Copy `.env.example` to `.env`; set `MYSQL_PASSWORD` to a local password before creating the XAMPP account. Create the database/user named by `MYSQL_DATABASE` and `MYSQL_USER` in phpMyAdmin or the XAMPP MySQL console, and grant that user privileges on that database. The bootstrap generates the other local secrets. Do not use `MYSQL_ROOT_PASSWORD` as the XAMPP root password.
4. In an Administrator PowerShell, if WSL setup is still required:

   ```powershell
   wsl --install -d Ubuntu-24.04
   ```

   Restart Windows if requested, then finish the Ubuntu first-run username/password setup.
5. From the repository root, run:

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\scripts\bootstrap.ps1
   ```

   Bootstrap creates `.env` from the example, generates local-only secrets and an application key when placeholders are present, builds the images, starts services, registers the crAPI routes, and runs migrations/seeders.
6. Open http://127.0.0.1:5173 and register an account.
7. Create a project and environment. Set the environment base URL to `http://apisix:9080` when assessments run from the worker container.
8. Create an APISIX gateway connection with management URL `http://apisix:9180` and the read-only key from the local `.env`, then test and synchronize it.

The local `.env` is ignored by git. Do not copy its credentials outside this isolated environment. Its `COMPOSE_PROFILES=chatbot` setting starts Chroma and crAPI chatbot because crAPI web's Nginx config requires the chatbot service name to resolve at startup.
The optional Docker MySQL service is disabled by default and retains its existing volume. To use it instead of XAMPP, set `DB_HOST=mysql` in `.env` and explicitly start Compose with `--profile docker-db`; its host port defaults to 3307.

## Verify

```powershell
docker compose --env-file .env -f infra/docker-compose.yml --compatibility ps
curl.exe -i http://127.0.0.1:8000/up
curl.exe -i http://127.0.0.1:5173/
curl.exe -i http://127.0.0.1:9080/health
```

Inspect failures with:

```powershell
docker compose --env-file .env -f infra/docker-compose.yml --compatibility logs --tail=100
```

Worker unit tests can run in the worker image with:

```powershell
docker compose --env-file .env -f infra/docker-compose.yml --compatibility run --rm worker python -m unittest discover -s tests
```

For code iteration, rebuild the changed service with `docker compose ... up -d --build <service>`. No container startup or end-to-end result should be treated as verified until the checks above pass on the target machine.

