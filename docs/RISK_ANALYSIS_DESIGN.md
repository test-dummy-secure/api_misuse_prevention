# Risk Analysis Design

## Purpose

Provide transparent, explainable risk analysis for projects and APIs based on assessment findings and context. Risk scoring must not be confused with security assurance or assessment coverage.

## Current implementation

- No dedicated `RiskAnalysisService`.
- Dashboard includes simple counts: findings, critical/high findings, assessed/pending APIs.
- Reports include severity distribution and simple executive summary counts.
- No configurable risk factors, no explainability payload, no project/API risk trend model.

## Principles

- **Transparent**: every risk score shows factors and weights.
- **Configurable**: weights/thresholds can be tuned per organization/project/profile (future).
- **Evidence-based**: verified findings carry more confidence than potential/inconclusive.
- **No false assurance**: untested/blocked/inconclusive reduce confidence, not risk to zero.
- **Separate metrics**: risk score != coverage != compliance.

## Risk inputs

| Factor | Source | Example |
|---|---|---|
| Severity | SecurityFinding.severity | Critical=5 ... Informational=0 |
| Finding classification/confidence | Verified/Potential/Config/Informational | Verified weighted higher |
| Exploitability | Test definition metadata/manual override | Public unauth endpoint + IDOR higher |
| Exposure | DiscoveredApi.exposure/gateway metadata | External > Unknown > Internal |
| Data sensitivity | API category/profile metadata | Payment/Auth/PII higher |
| Business impact | Project/API profile | Admin/payment critical |
| Remediation status | Finding.status | Open > Accepted > Resolved/FP |
| Assessment confidence | Result status/evidence completeness | Inconclusive/blocked lowers confidence |

## Scoring model (proposed)

### Finding risk
`finding_risk = severity_weight * classification_weight * exposure_weight * sensitivity_weight * exploitability_weight`

### Confidence
`confidence = evidence_completeness * verification_factor * assessment_quality_factor`

### API risk
Aggregate open findings using weighted max + capped sum:
`api_risk = min(100, w_max*max(finding_risk) + w_sum*capped_sum(top_n_findings) + context_adjustments)`

### Project risk
Aggregate API risks by exposure and criticality:
`project_risk = weighted_percentile(api_risks) + critical_open_finding_penalty`

All formulas, weights, and caps must be stored with the calculation version.

## Coverage (separate metric)

`assessment_coverage = completed_applicable_checks / total_applicable_checks * 100`

Completed applicable checks = `Passed + Failed` only.
`Blocked`, `Inconclusive`, `Not Tested`, `Pending`, `Running` are not passed and not completed-applicable.

## Explainability payload

```json
{
  "score": 78.4,
  "level": "High",
  "version": "risk-v1",
  "factors": [
    {"name":"severity","value":"Critical","weight":5,"contribution":30},
    {"name":"exposure","value":"external","weight":1.5,"contribution":12}
  ],
  "confidence": 0.82,
  "limitations": ["2 checks inconclusive", "no deep assessment performed"]
}
```

## UI/reporting requirements

- Project dashboard: risk trend, top risky APIs, severity distribution, confidence/coverage.
- API detail: risk score, factor breakdown, findings, remediation status.
- Reports: include methodology, formula/version, factor weights, limitations, and separation from coverage.

## Gaps / next work

1. Implement `RiskAnalysisService` and configuration table.
2. Add risk snapshots for historical trends.
3. Add explainability fields to API/report payloads.
4. Add per-category sensitivity defaults and project overrides.
5. Add tests for scoring, capping, and confidence behavior.
6. Ensure UI labels never present risk as "secure/insecure" binary.
