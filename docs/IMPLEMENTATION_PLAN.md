# Implementation Plan

## Phase 1 - Foundation

Completed:

- Laravel API structure and Sanctum authentication.
- Vue application shell and Pinia authentication state.
- Project and environment CRUD.
- MySQL/Redis infrastructure definitions.

## Phase 2 - Local target environment

In progress:

- APISIX, crAPI, MySQL and Redis Compose services.
- Loopback-only host port mappings.
- crAPI route provisioning scripts.
- Runtime verification is still pending.

## Phase 3 - Gateway discovery

Completed:

- APISIX adapter.
- Paginated resource retrieval.
- Route, service and upstream normalization.
- Synchronization run history and removed-resource tracking.
- Vue API inventory.

## Phase 4 - Assessment orchestration

Implemented in code, pending runtime verification:

- Assessment run creation and approval.
- API selection and test selection.
- Redis job dispatch.
- Cancellation and retry.
- Worker result ingestion.
- Finding and evidence persistence.

## Phase 5 - Reporting

Implemented in code:

- JSON and CSV report generation.
- Severity, coverage and discovery summaries.
- Assessment history included in report payloads.

Not yet implemented:

- PDF export.
- Excel export.
- Saved report comparison workflow.

## Phase 6 - Hardening

- Add integration tests.
- Add worker module coverage.
- Validate real APISIX/crAPI behavior.
- Add access-token and credential rotation documentation.
- Complete PDF, Excel and comparison exports.
