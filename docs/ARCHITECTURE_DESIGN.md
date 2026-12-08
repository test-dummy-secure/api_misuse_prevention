# Architecture Design Document

## 1. Project Overview

**Project:** API Misuse Prevention / Project-Wise API Security Assessment and Reporting Platform

This platform helps teams onboard API gateways, discover gateway-managed APIs into a project-scoped inventory, run authorized security assessments, and generate evidence-based findings/reports.

The current implementation is a working MVP/vertical slice focused on **Apache APISIX** (gateway-only discovery), with a capability-driven design for adding more gateways.

## 2. Goals and Scope

### Goals
- Provide a project-wise workflow: `Project -> Environment -> Gateway Connection -> Discovered APIs -> Assessment Runs -> Findings/Reports`.
- Discover APIs **only** from gateway management/control-plane interfaces (v1).
- Support security testing with explicit approval, scope controls, and auditable evidence.
- Produce reports from real stored data (no “secure” claim from absence of findings).
- Keep architecture extensible for additional gateway adapters and scan engines.

### In Scope (current)
- Single-organization usage (initial).
- Laravel API backend + Vue SPA frontend.
- XAMPP MariaDB/MySQL as active DB.
- Redis-backed queue/worker communication.
- Python security worker (custom checks) + OWASP ZAP MVP integration.
- Docker Compose local stack.
- APISIX live adapter (implemented).

### Out of Scope (v1 / not implemented)
- Repo/source-code scanning, frontend crawling, runtime traffic/log ingestion, or independent OpenAPI crawling for discovery.
- Full RBAC/org-member model, SSO/OAuth2/OIDC day-one.
- Full ZAP parity (auth contexts/scripts/policy tuning/dedupe/rich mapping).
- PDF/Excel reports, alerts/notifications, scheduling, risk engine maturity.
- Production-grade multi-tenant hardening.

## 3. Architecture Style

- **Modular monolith backend**: Laravel application organized by domains (Auth, Projects/Environments, Gateway, Discovery, Assessment, Findings, Reports, Dashboard, Audit).
- **SPA frontend**: Vue 3 (Composition API) + Pinia + Vue Router + PrimeVue/Tailwind.
- **Asynchronous worker model**:
  - Laravel queue worker handles background discovery sync jobs.
  - Python security worker consumes assessment jobs from Redis and posts results back to Laravel internal API.
- **Adapter/registry pattern** for gateway integrations.
- **DB as system of record**; Redis as queue/cache transport.

## 4. High-Level Component Diagram

```mermaid
flowchart LR
    U[User / Browser] --> FE[Vue 3 SPA\nVite + PrimeVue + Pinia]
    FE -->|REST + Sanctum token| API[Laravel API]

    API --> DB[(MySQL/MariaDB\nXAMPP)]
    API --> R[(Redis)]

    API -->|dispatch SyncGatewayConnection job| Q[Laravel Queue Worker]
    Q --> DS[DiscoveryService]
    DS --> GA[Gateway Adapter Registry]
    GA --> APISIX[APISIX Admin API\n(control plane)]

    API -->|enqueue assessment jobs\nsecurity:jobs| R
    SW[Python Security Worker] -->|BRPOP security:jobs| R
    SW -->|HTTP checks / ZAP API| TARGET[Target APIs via Gateway/Base URL]
    SW --> ZAP[OWASP ZAP\n(optional engine)]
    SW -->|POST results| INT[Laravel Internal Worker Results API]

    API --> REP[Reports/Findings/Dashboard]
    REP --> DB
```

## 5. Runtime Components

### 5.1 Frontend (Vue SPA)
- **Location:** `frontend/`
- **Responsibilities:** authentication UI, project/environment/gateway CRUD UI, discovery inventory, assessment run creation/start/cancel/retry, findings review, report download, dashboard.
- **Key tech:** Vue 3, Composition API, Pinia (`auth` store), Vue Router, PrimeVue, Tailwind CSS, Axios.
- **Auth:** Bearer token stored client-side (session/local storage behavior via auth store) and attached by Axios interceptor.
- **API access pattern:** service modules (`frontend/src/services/*`) call Laravel REST endpoints.

### 5.2 Backend (Laravel API)
- **Location:** `backend/`
- **Responsibilities:** REST API, validation, ownership checks, persistence, audit logging, gateway integration, discovery orchestration, assessment orchestration, report generation.
- **Auth:** Laravel Sanctum personal access tokens (`/api/auth/*`).
- **Internal endpoint:** `/api/internal/worker/results` protected by `internal.worker` middleware/token.

### 5.3 Queue Worker (Laravel)
- **Location:** Docker `queue` service (same backend image/code).
- **Responsibilities:** executes queued discovery sync jobs (`SyncGatewayConnection`).

### 5.4 Security Worker (Python)
- **Location:** `security-worker/`
- **Responsibilities:** consumes assessment jobs from Redis, validates safety/scope, executes test modules (custom or ZAP), redacts evidence, publishes normalized results to Laravel internal API.
- **Key modules:** `runner.py`, `models.py`, `safety.py`, `scope.py`, `redaction.py`, `publisher.py`, `modules/*`.

### 5.5 Data Stores / Infra
- **MySQL/MariaDB (XAMPP):** primary system DB (`api_misuse`).
- **Redis:** queue transport (`security:jobs`) and cache/supporting runtime use.
- **Docker Compose:** local orchestration for backend, queue, frontend, worker, redis, APISIX, etcd, ZAP, crAPI demo app.

## 6. Backend Domain Design

### 6.1 Auth & Access
- Controllers: `AuthController`
- Sanctum token auth for user APIs.
- Current access model is simple owner-based project access (single-org initial). `EnsuresOwnership` concern used in controllers.

### 6.2 Project & Environment Management
- Models: `Project`, `Environment`
- APIs for project CRUD and project environments.
- Environment holds base URL and test/approval-related settings used by assessments.

### 6.3 Gateway Integration (Capability-Driven)
- **Contracts/Registry:** `GatewayAdapterInterface`, `GatewayAdapterRegistry`, `GatewayCapability`.
- **Implemented adapter:** `ApisixAdapter` (Admin API, `X-API-KEY`).
- **Unsupported adapters:** placeholder capabilities registered for future gateway types.
- **Controller:** `GatewayConnectionController` (CRUD, test, sync, sync runs).
- **Capabilities endpoint:** `GatewayCapabilityController` for UI-driven gateway type catalog.

**APISIX adapter behavior (current):**
- Test connection by reading routes page from Admin API.
- Fetch resources: routes/services/upstreams (paginated).
- Normalize resource payloads and checksums.
- Build Admin API URL from management URL (`/apisix/admin/...`).

### 6.4 Discovery (Gateway-Only)
- **Service:** `DiscoveryService`
- **Job:** `SyncGatewayConnection` (queued)
- **Models:** `GatewayConnection`, `GatewayResource`, `DiscoveredApi`, `DiscoverySyncRun`
- **Flow:** create sync run -> queue job -> fetch/normalize/upsert resources & discovered APIs -> mark removals -> store stats/warnings/status.

**Invariant:** no repo/traffic/frontend/log/independent OpenAPI discovery. Gateway metadata only.

### 6.5 Assessment Orchestration
- **Controller:** `AssessmentRunController`
- **Orchestrator:** `AssessmentOrchestrator`
- **Models:** `AssessmentRun`, `AssessmentApiItem`, `AssessmentResult`, `SecurityTestDefinition`
- **Flow:** create run (approved scope + selected APIs + engine) -> dispatch jobs to Redis `security:jobs` -> worker executes -> internal API ingests results.
- **Engines:** `custom` and `zap` (MVP).
- **Applicability:** test definitions mapped by key/category; wildcard method matching (`*`/`ANY`) supported.

### 6.6 Result Ingestion & Findings
- **Ingestor:** `WorkerResultIngestor`
- **Internal endpoint:** `InternalWorkerResultController` (worker token protected)
- **Models:** `SecurityFinding`, `FindingEvidence`
- **Behavior:**
  - upserts `AssessmentResult`
  - creates/updates `SecurityFinding` for vulnerability/weakness/failure outcomes
  - stores redacted evidence
  - resolves existing finding when result is no longer a finding-type outcome

### 6.7 Reporting & Dashboard
- **Controllers:** `ProjectReportController`, `DashboardController`
- **Report formats:** JSON and CSV (PDF/Excel planned).
- **Report content:** project metadata, scope/run context, discovered/assessed counts, assessment results, findings, limitations.
- **Dashboard:** aggregated counts and latest audit activity.

### 6.8 Audit & Redaction
- **Audit:** `AuditService` + `AuditLog` records key actions.
- **Redaction:** `RedactionService` (backend) and worker redaction utilities sanitize sensitive values before storage/logging/output where applicable.

## 7. Frontend Design

### 7.1 App Structure
- `App.vue` root shell with router/toast/confirm services.
- `components/AppShell.vue` layout (dark sidebar + light content, collapsible sidebar).
- `views/*` for Dashboard, Projects, Gateway Connections, Discovered APIs, Assessments, Findings, Login/Register.
- `services/*` Axios API wrappers.
- `stores/auth.js` Pinia auth/session store.

### 7.2 UI/UX Behavior (current)
- Sidebar toggle (collapsed by default on desktop).
- Manual action refreshes after create/update/test/sync/start/cancel/retry.
- Visibility/focus-based auto-refresh (no constant polling loop).
- Assessment page has active-run progress overlay and targeted polling while a run is active.
- Login shows field-specific errors (unregistered email vs incorrect password).

## 8. Data Model (Core Entities)

- **User**: account owner/auth identity.
- **Project**: assessment scope container; owned by user.
- **Environment**: deployment context (base URL, test flags).
- **GatewayConnection**: gateway mgmt endpoint + encrypted credentials + status.
- **GatewayResource**: normalized raw gateway resource record.
- **DiscoveredApi**: canonical API inventory item discovered from gateway.
- **DiscoverySyncRun**: sync execution history/stats/errors.
- **SecurityTestDefinition**: test catalog metadata (key/category/applicability).
- **AssessmentRun**: assessment execution request/context.
- **AssessmentApiItem**: API selected for an assessment run.
- **AssessmentResult**: per-test outcome for an API item.
- **SecurityFinding**: actionable security issue record.
- **FindingEvidence**: redacted evidence linked to finding.
- **ProjectReport**: generated report metadata/file reference.
- **AuditLog**: action trail.

## 9. Key Flows

### 9.1 Gateway Connection + Discovery
1. User creates gateway connection (APISIX, management URL, API key, project/environment).
2. Backend validates, encrypts credentials, stores connection.
3. User triggers **Test**: backend calls adapter test (read-only check).
4. User triggers **Sync**: backend creates `DiscoverySyncRun` and dispatches queue job.
5. Queue worker executes `DiscoveryService`:
   - fetch resources from gateway control plane
   - normalize + upsert `GatewayResource`/`DiscoveredApi`
   - mark removed items
   - save sync stats/status

### 9.2 Assessment Execution
1. User selects project/environment/APIs/engine and confirms approval.
2. Backend creates `AssessmentRun` + `AssessmentApiItem`s.
3. `AssessmentOrchestrator` builds jobs and pushes to Redis `security:jobs`.
4. Python worker consumes jobs, applies safety checks, runs module/ZAP, redacts evidence.
5. Worker posts results to internal Laravel endpoint.
6. `WorkerResultIngestor` stores results and creates/updates findings.

### 9.3 Reporting
1. User generates report for a project (optionally by assessment run) in JSON/CSV.
2. Backend builds payload from DB (scope, counts, results, findings, limitations).
3. File is stored and downloadable via authenticated endpoint.

## 10. Security and Safety Controls

- **Gateway-only discovery invariant** (v1).
- **Encrypted gateway credentials** at rest; UI does not expose stored secret values.
- **Read-only discovery intent** (least privilege / viewer key recommended).
- **Sanctum-authenticated user APIs**; internal worker endpoint protected by shared token middleware.
- **Assessment safety controls** (worker): approval/scope checks, host/scheme controls, rate limiting, max requests, timeouts, redaction, fail-closed behavior.
- **Audit logging** for important actions.
- **Redaction** in backend/worker/UI for sensitive fields.
- **Honest result model**: Not Applicable / Inconclusive / Blocked are distinct from Pass/Fail.

## 11. Deployment / Local Runtime

### 11.1 Docker Compose (local)
Primary services (from `infra/docker-compose.yml`):
- `backend` (Laravel API)
- `queue` (Laravel queue worker)
- `frontend` (Vue dev server)
- `worker` (Python security worker)
- `redis`
- `apisix` + `etcd`
- `zap` (OWASP ZAP API mode)
- `crAPI` services (demo target)

### 11.2 Active Database
- **XAMPP MariaDB/MySQL** is the active DB (not Docker MySQL by default).
- Typical local DB: `api_misuse` on host `3306`.

### 11.3 Config/Secrets
- `.env` for local config (gitignored).
- Gateway credentials encrypted in DB.
- Worker internal token shared between backend and worker.

## 12. Observability and Operational Notes

- Discovery sync runs track status/stats/errors (`DiscoverySyncRun`).
- Assessment runs track status/timestamps/errors.
- Worker logs job execution and result publishing.
- Audit logs capture user/system actions.
- Dashboard exposes aggregate metrics and recent activity.

## 13. Known Limitations / Next Architecture Steps

- Only **APISIX** adapter is live-implemented; other gateways need real adapters + config/auth mapping.
- Wildcard routes (`*`, `/path/*`) need better concrete endpoint targeting for deeper assessments.
- ZAP integration is MVP (no full context/auth/script/policy tuning).
- No PDF/Excel export yet; JSON/CSV only.
- RBAC/project membership, notifications/alerts, scheduling, and richer risk scoring are pending.
- Frontend auto-refresh is focus/visibility-based (no real-time push/SSE/WebSocket).

## 14. Design Principles (Current)

- **Gateway-only discovery in v1**
- **Safety before depth** (approved, scoped, rate-limited testing)
- **Evidence-based reporting** (no false assurance)
- **Extensible by adapter/engine** (gateway adapters, scan engines)
- **Simple, auditable MVP architecture** over premature microservice complexity
