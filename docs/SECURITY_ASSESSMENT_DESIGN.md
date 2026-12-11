# Security Assessment Design

## Purpose

Define how the platform plans, authorizes, executes, ingests, and reports API security assessments. Assessments are **authorized, scoped, evidence-based** activities; absence of findings is not proof of security.

## Current implementation (baseline)

- Laravel creates assessment runs/items/results and dispatches jobs to Redis `security:jobs`.
- Python worker (`security-worker/`) consumes jobs, validates safety, executes read-only modules, redacts evidence, posts results to Laravel internal endpoint.
- `WorkerResultIngestor` persists results, findings, evidence; updates run/item completion.
- Frontend supports creating/starting/canceling/retrying runs and viewing findings/reports.

### Verified baseline

- Assessment run can complete end-to-end after Redis prefix fix.
- Current worker policy allows only `GET`, `HEAD`, `OPTIONS`.
- Unsupported/not-applicable checks return `Not Applicable`/`Not Tested` as appropriate; inconclusive remains inconclusive.

## Assessment modes (implemented)

| Mode | Intent | Default | Allowed actions |
|---|---|---|---|
| `passive` | Metadata/configuration review only | No | Gateway policy audit and other definitions whose `applicability.execution` is `metadata`; **no target traffic** |
| `safe_active` | Low-risk, read-only, explicitly authorized checks | **Yes** | GET/HEAD/OPTIONS, bounded rate/request budget, allowlisted hosts, controlled inputs |
| `deep` | Broader authorized testing with controlled identities/data | Reserved | Not enabled in this deployment; API validation rejects it with a clear message |

The run stores `assessment_runs.mode` (default `safe_active`) and mirrors it into `scope.mode`.
Omitting `mode` keeps the previous read-only behaviour exactly.

Planner rules by mode:

- `passive`: only definitions with `applicability.execution = metadata` are selected, regardless of engine or category. The worker job mode is `metadata`, which skips network-scope checks because no request is sent. The runner refuses `metadata` mode for any module that is not explicitly `metadata_only`.
- `safe_active`: existing selection is unchanged. Definitions marked `applicability.opt_in` (gateway audit, business logic invariants, input validation reflection) run only when the operator lists their test key explicitly.
- `deep`: rejected at creation until a separate approval workflow exists.

## Gateway policy audit (model 2a)

`GATEWAY_POLICY_AUDIT` is an opt-in, metadata-only definition. It reviews route plugin metadata already collected by discovery:

- authentication plugin presence (key-auth/jwt-auth/openid-connect/etc.)
- `hide_credentials` on auth plugins
- rate limiting (`limit-req`/`limit-count`/`limit-conn`)
- wildcard CORS, especially with credentials
- serverless function plugins
- request validation on write methods (observation only)

The module reads `DiscoveredApi.plugins` and never calls the target API. It currently applies to APISIX routes; AWS API Gateway rows are reported as not applicable because that adapter does not expose plugin policy metadata. Missing controls are phrased as observations or low/medium configuration weaknesses where an upstream layer may still enforce them.

## Coverage and risk ledger (additive)

`GET /api/projects/{project}/coverage` and the project report `coverage_ledger` field summarize:

- APIs discovered vs. APIs actually assessed
- per-API latest result per test definition (passed/failed/blocked/inconclusive/not-tested/not-applicable)
- coverage percentage based only on applicable results
- open findings by severity
- explainable risk score; every added point is listed as a factor

Coverage is descriptive, not an assurance claim. Blocked, inconclusive, not-tested and not-applicable results never count as passed.

## Idempotent result ingestion

`WorkerResultIngestor` collapses an exact duplicate delivery of an already-terminal result. The fingerprint ignores timing fields (`started_at`, `finished_at`, `executed_at`, `requests_sent`) so a redelivered message does not recreate findings or evidence. A genuine retry resets the result to pending and still flows through the normal path.

## Safety and authorization controls

Required controls:
- Explicit assessment approval before start.
- Approved scope: project, environment, gateway connection, API IDs, hosts, methods, time window, rate/request limits.
- Environment policy: production defaults to Passive; Safe/Deep require elevated authorization.
- Controlled credentials/test identities; secrets encrypted, never plaintext in logs.
- Allowlist hosts and optional HTTP only for isolated local targets.
- Rate limit, max requests, timeouts, cancellation.
- Redaction of tokens/passwords/PII/secrets in evidence and logs.
- Audit trail for create/start/cancel/retry/result ingestion/report generation.

## Test planning

Inputs:
- API category mappings and confidence
- HTTP method/path/params
- Auth/authz metadata from gateway
- Environment and exposure
- Test profile (target)
- Assessment mode and approved scope
- Available test definitions/modules

Planner output:
- Selected applicable test definitions with rationale
- Preconditions and required credentials
- Estimated request budget
- Blocked/not-applicable tests with reason

Current planner is basic: active definitions filtered by test keys, method applicability, category match, with config/authz fallback.

## Test definition model

`security_test_definitions` fields:
- `key`, `name`, `category`, `description`
- `owasp_refs` (array)
- `applicability` (methods/requires/tags)
- `severity_default`
- `active`

Target additions:
- `mode_minimum` (passive/safe_active/deep)
- `requires_credentials`, `requires_test_identities`
- `evidence_schema`, `expected_outcomes`
- `safe_by_default`, `destructive` (must be false for automated engine unless special approved workflow)
- `remediation_guidance`

## Execution architecture

```mermaid
flowchart TD
    A[Create AssessmentRun] --> B[Validate ownership/scope/approval]
    B --> C[Create AssessmentApiItems + AssessmentResults Pending]
    C --> D[Start run]
    D --> E[Dispatch Redis jobs security:jobs]
    E --> F[Python worker BLPOP]
    F --> G[Safety preflight + scope validation]
    G --> H[Select module / Not Tested]
    H --> I[Execute bounded read-only checks]
    I --> J[Redact evidence]
    J --> K[POST /api/internal/worker/results]
    K --> L[WorkerResultIngestor persists result/finding/evidence]
    L --> M[Update item/run status]
    M --> N[Dashboard/Findings/Reports]
```

## Result model

Assessment result statuses:
- `Passed`, `Failed`, `Inconclusive`, `Blocked`, `Not Applicable`, `Not Tested`, `Pending`, `Running` (lifecycle).

Finding classifications:
- `Verified Vulnerability`, `Potential Vulnerability`, `Configuration Weakness`, `Informational`, `Inconclusive`.

Severity:
- `Critical`, `High`, `Medium`, `Low`, `Informational`.

Rules:
- **Verified** requires concrete evidence and safe reproducibility context.
- **No finding from absence**: lack of failure does not mark secure.
- **Blocked/Inconclusive/Not Tested** never count as passed.
- Evidence must be redacted before storage/display/export.

## Current worker modules

Registered test keys: `BOLA_OBJECT_ACCESS`, `BROKEN_AUTH_TOKEN_HANDLING`, `OBJECT_PROPERTY_EXPOSURE`, `RATE_LIMIT_POLICY`, `BFLA_FUNCTION_ACCESS`, `SECURITY_CONFIG_REVIEW`, `GATEWAY_POLICY_AUDIT`, `BUSINESS_LOGIC_INVARIANTS`, `INPUT_VALIDATION_REFLECTION`, plus `zap.passive_scan`/`zap.active_scan`. Category fallbacks remain for authorization, authentication, business logic, data exposure, gateway configuration, input validation, rate limiting, security configuration and ZAP.

## Testing the assessment slice

Worker unit tests (no live target required):

```bash
cd security-worker
python -m pip install -r requirements.txt
python -m unittest discover -s tests -v
```

Backend/API smoke test (requires MySQL, Redis and worker):

1. Run migrations and seed definitions: `php artisan migrate` and `php artisan db:seed --class=SecurityTestDefinitionSeeder`.
2. Synchronize an APISIX connection so `discovered_apis.plugins` is populated.
3. Create a `passive` run for at least one API. Confirm `mode` is returned, start it, and verify a `GATEWAY_POLICY_AUDIT` result is produced with `requests_sent = 0`.
4. Create a `safe_active` run without test keys and confirm the selection matches the previous defaults (no gateway audit unless explicitly requested).
5. Re-post the same worker result payload to `/api/internal/worker/results` and confirm no duplicate findings/evidence rows appear.
6. Call `GET /api/projects/{project}/coverage` and generate a JSON report; confirm the ledger and limitations are present.

## Gaps / next work

1. Environment-aware production safeguards and approval workflows (production defaults to passive).
2. Test profile management and a richer planner with rationale per selected definition.
3. Scheduling, pause/resume, progress events, per-job logs.
4. Controlled credential/test identity model and secret references.
5. Additional safe test modules and OWASP API Top 10 mapping coverage.
6. Assessment detail UI with timeline/evidence/logs.
7. Gateway adapters beyond APISIX/AWS (Kong/Azure/Apigee) — deferred until the standalone product is stable.
8. Integration tests for dispatch -> worker -> ingestion -> report (worker unit tests exist; Laravel/CI wiring is still missing).
