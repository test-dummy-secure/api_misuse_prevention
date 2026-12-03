# Implementation Plan

## Baseline status (2026-12-04)

Baseline vertical slice is running on **XAMPP MariaDB** + Dockerized APISIX/crAPI/Redis/frontend/backend/queue/worker. Verified: auth, project/env/gateway CRUD, APISIX test/sync, discovery, assessment dispatch/worker ingestion, findings, JSON/CSV report generation.

Known baseline fixes applied: APISIX `page_size>=10`, `REDIS_PREFIX=""` alignment, Docker MySQL removed from active stack.

## Phase 0 - Architecture alignment (in progress)

- [x] Inspect workspace and current implementation.
- [x] Create/align required design docs: gateway integration, API discovery, API classification, security assessment, risk analysis, reporting.
- [x] Document all-gateway capability matrix (design for all types; incremental adapters).
- [x] Update progress/gap audit.
- [ ] Finalize ERD delta for org/RBAC/modes/profiles/risk/scheduling.
- [ ] Define API contracts for new modules.

## Phase 1 - Foundation hardening

- [x] Laravel API + Sanctum auth.
- [x] Project/environment CRUD.
- [x] Basic audit logging.
- [ ] Single-organization model and `organization_id` scoping.
- [ ] RBAC: roles/permissions/project members, policies/gates, admin UI/API.
- [ ] Broaden audit coverage.

## Phase 2 - Gateway framework (all gateway types)

- [x] APISIX adapter (reference).
- [ ] Adapter registry/factory and capability interface.
- [ ] Gateway config schemas by type/auth model.
- [ ] DiscoveryIssue persistence/UI for unsupported/partial/permission errors.
- [ ] Mock/fixture adapter for no-access gateway onboarding.
- [ ] Incremental adapters: Kong, AWS API Gateway, Azure APIM, Apigee, NGINX/others per access/priority.

## Phase 3 - Discovery, inventory, mapping

- [x] APISIX discovery/normalization/dedup/sync history.
- [ ] Manual project mapping and reassignment with audit.
- [ ] Uncertain mapping review queue.
- [ ] Cross-environment API identity handling.
- [ ] Large-data pagination/indexing review.

## Phase 4 - Classification and test profiles

- [x] Category suggestions with confidence/reason; manual review.
- [ ] Category management API/UI.
- [ ] Rule/versioned classifier configuration.
- [ ] Test profile model/API/UI (scope, mode, categories, rate limits, credentials).
- [ ] Passive/Safe Active/Deep assessment modes; production defaults to Passive.

## Phase 5 - Security assessment engine

- [x] Redis-dispatched Python worker, safety preflight, redaction, result ingestion.
- [x] Limited read-only modules and seeded definitions.
- [ ] Test planner service with applicability/preconditions/credentials.
- [ ] Expand safe test modules mapped to OWASP API Top 10.
- [ ] Scheduling, pause/resume, progress/log streaming, controlled test identities.
- [ ] Stronger authorization/scope objects and evidence lifecycle.

## Phase 6 - Findings, risk, reporting

- [x] Findings/evidence persistence, JSON/CSV reports.
- [ ] Transparent configurable RiskAnalysisService with explainability.
- [ ] Org/project dashboards from real aggregated queries.
- [ ] Async PDF/Excel/CSV/JSON report generation with required sections.
- [ ] Assessment comparison and remediation tracking.

## Phase 7 - Hardening and production readiness

- [ ] PHPUnit/Pest backend tests, frontend tests, worker pytest coverage, E2E smoke.
- [ ] Security hardening: SSRF protections, secret handling, rate limiting, audit completeness.
- [ ] Performance: indexes, query optimization, chunked jobs, caching/materialized summaries.
- [ ] Deployment docs, backup/restore, credential rotation, observability.
