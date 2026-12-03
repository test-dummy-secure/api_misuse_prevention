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

## Assessment modes (target)

| Mode | Intent | Default | Allowed actions |
|---|---|---|---|
| Passive | Metadata/configuration review only; no active probing beyond normal discovery metadata | **Production default** | Gateway metadata checks, schema/config review, no crafted exploit traffic |
| Safe Active | Low-risk, read-only, explicitly authorized checks | Non-prod by explicit choice | GET/HEAD/OPTIONS, bounded rate/request budget, allowlisted hosts, controlled inputs |
| Deep | Broader authorized testing with controlled identities/data | Explicit opt-in only | May include carefully scoped state-changing tests only with strong safeguards; never DoS/destructive/uncontrolled brute force |

**Current state:** no first-class mode field; behavior is closest to Safe Active/read-only with explicit approval.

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

Registered test keys/categories include: BOLA/object access, broken auth token handling, object property exposure/data exposure, rate limit policy, BFLA/function access, security configuration, authorization/authentication/business logic/input validation modules where implemented. Actual execution depends on applicability and safe preflight.

## Gaps / next work

1. First-class assessment mode field and policy enforcement.
2. Test profile management and planner service.
3. Scheduling, pause/resume, progress events, per-job logs.
4. Controlled credential/test identity model and secret references.
5. Expand safe test modules and OWASP API Top 10 mapping coverage.
6. Environment-aware production safeguards and approval workflows.
7. Assessment detail UI with timeline/evidence/logs.
8. Integration tests for dispatch -> worker -> ingestion -> report.
