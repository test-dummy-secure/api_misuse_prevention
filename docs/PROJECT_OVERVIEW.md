# Project Overview

The platform inventories APIs registered in Apache APISIX, suggests metadata-based categories, runs approved and bounded checks through a Python worker, stores evidence in Laravel/MySQL, and exports findings and coverage as JSON or CSV.

Gateway configuration is the only discovery source. The platform does not scan source repositories, frontend bundles, traffic or arbitrary OpenAPI hosts. A route's presence is not proof of public exposure or application behavior.

## Components

- Laravel 13 REST API and queue worker
- Vue 3 + Vite frontend
- Python 3.12 security worker
- MySQL and Redis
- Apache APISIX and isolated OWASP crAPI test services

See [Architecture](ARCHITECTURE.md), [Development Setup](DEVELOPMENT_SETUP.md), and [Project Progress](PROJECT_PROGRESS.md) for runtime state.
