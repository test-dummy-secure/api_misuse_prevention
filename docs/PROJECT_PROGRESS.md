
## Requirement gap audit (2026-12-04)

| Area | Status | Notes |
|---|---|---|
| Gateway-only discovery | Partial | APISIX Admin API only; invariant documented. No other discovery sources implemented. |
| All gateway types supported | Partial (design) | Capability matrix added in `GATEWAY_INTEGRATION_DESIGN.md`; only APISIX adapter implemented. |
| Auth/RBAC/org/project members | Partial | Sanctum + owner checks; roles/permissions tables exist but full RBAC/policies/project members/org management missing. |
| Projects/environments | Implemented (basic) | CRUD and ownership checks present. |
| Gateway connections | Implemented (APISIX) | Test/sync/history/secret encryption; no multi-auth/capability-driven config UI. |
| Discovery/normalization/dedup/history | Implemented (basic) | Sync runs, checksums, removed marking, warnings. Missing DiscoveryIssue model/UI. |
| Project-wise mapping | Missing/partial | APIs tied by connection/project; no uncertain mapping queue, no reassignment workflow with audit. |
| Classification | Partial | Auto suggestions + manual review + confidence/reason. No category admin UI/API/rule versioning. |
| Test profiles/modes/scheduling | Missing | No Passive/Safe Active/Deep mode model; no profiles; no schedule/pause/resume/progress detail. |
| Security engine | Partial | Python worker + safety/redaction + limited modules. Many required checks/categories unimplemented. |
| Assessment orchestration | Partial | Create/start/cancel/retry + Redis dispatch + ingestion works; missing full scope/authorization objects and controls. |
| Findings/risk | Partial/Missing | Findings/evidence exist; transparent risk engine missing. |
| Dashboards/reports | Partial | Basic dashboard and JSON/CSV reports. Missing org/project rich dashboards, PDF/Excel, required report sections. |
| Audit/history | Partial | Key actions logged; needs broader coverage. |
| Required docs | Improved | Added gateway/classification/assessment/risk design docs; still need ongoing alignment and API contracts. |
| Automated tests | Missing/partial | Worker tests exist; backend/frontend automated suites missing/not run in this pass.

## Recommended next plan

1. **Phase A - Architecture alignment**: finalize required docs/contracts, ERD updates, all-gateway capability registry, explicit scope/mode/risk models.
2. **Phase B - Platform foundation**: organization single-tenant model, RBAC/project members, policies, audit expansion.
3. **Phase C - Gateway framework**: adapter registry + config schemas + capability API; add mock/fixture adapter path for no-access gateways; keep APISIX reference.
4. **Phase D - Inventory & assessment planning**: manual mapping/reassignment, category management, test profiles, Passive/Safe Active/Deep modes, scheduling/pause/resume.
5. **Phase E - Risk/reporting/hardening**: risk engine, rich dashboards, async PDF/Excel/CSV/JSON reports, expanded safe tests, PHPUnit/Vitest/pytest/E2E, performance/index tuning.