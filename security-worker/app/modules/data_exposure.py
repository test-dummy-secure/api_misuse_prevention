"""JSON response data-exposure checks.

Explicit ``forbidden_response_fields`` can produce a Verified finding because
the operator has declared the field must not be returned. Opportunistic
sensitive-key and PII scans are reported as Potential at most.
"""

from __future__ import annotations

from ..models import Severity
from ..redaction import is_sensitive_key
from ._common import (
    body_sensitive_signals,
    get_json_path,
    http_failure_outcome,
    inconclusive,
    is_meaningful,
    metadata_bool,
    metadata_list,
    not_applicable,
    passed,
    potential,
    verified,
)
from .base import ModuleOutcome, SecurityModule

_DEBUG_KEYS = {
    "debug",
    "trace",
    "stack",
    "stacktrace",
    "exception",
    "sql",
    "query",
    "internal",
    "environment",
    "env",
}


def _debug_paths(value, prefix: str = "", depth: int = 0) -> list[str]:
    if depth > 6:
        return []
    paths: list[str] = []
    if isinstance(value, dict):
        for key, item in value.items():
            key_text = str(key)
            path = f"{prefix}.{key_text}" if prefix else key_text
            if key_text.lower() in _DEBUG_KEYS and is_meaningful(item):
                paths.append(path)
            else:
                paths.extend(_debug_paths(item, path, depth + 1))
    elif isinstance(value, list):
        for index, item in enumerate(value[:20]):
            paths.extend(_debug_paths(item, f"{prefix}[{index}]", depth + 1))
    return paths


class DataExposureModule(SecurityModule):
    key = "data_exposure"
    category = "Data Exposure"
    owasp = "API3:2023 Broken Object Property Level Authorization"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_data_exposure"):
            return False, "data exposure checks disabled by job metadata"
        if ctx.api.method.upper() != "GET":
            return False, "data exposure checks only run against GET endpoints"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        try:
            observation = ctx.get(use_primary=ctx.primary_credential_available)
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence = [ctx.evidence_for(observation)]

        if observation.is_auth_denied:
            return inconclusive(
                ctx,
                "the response was denied before data exposure could be assessed",
                reason=f"status {observation.status_code}",
                evidence=evidence,
            )
        if not observation.is_success:
            return inconclusive(
                ctx,
                "data exposure checks require a successful response",
                reason=f"status {observation.status_code}",
                evidence=evidence,
            )
        if not observation.is_json:
            return not_applicable(ctx, "the response is not JSON")

        parsed = observation.json_body()
        if parsed is None:
            return inconclusive(
                ctx,
                "the response Content-Type advertised JSON but the body did not parse",
                evidence=evidence,
            )

        forbidden = metadata_list(
            ctx,
            "forbidden_response_fields",
            "forbidden_fields",
            "must_not_return_fields",
        )
        if forbidden:
            exposed = []
            for field in forbidden:
                found, value = get_json_path(parsed, field)
                if found and is_meaningful(value):
                    exposed.append(field)
            if exposed:
                severity = (
                    Severity.HIGH
                    if any(is_sensitive_key(field.split(".")[-1]) for field in exposed)
                    else Severity.MEDIUM
                )
                return verified(
                    ctx,
                    "the response returned fields declared forbidden for this endpoint",
                    severity=severity,
                    impact=(
                        "Callers may receive data that the application owner expects to "
                        "withhold."
                    ),
                    recommendation=(
                        "Remove or authorize the affected response fields, then re-test "
                        "with the same request."
                    ),
                    evidence=evidence,
                    assertions=[
                        {
                            "assertion": "forbidden_fields_absent",
                            "expected": True,
                            "observed": False,
                            "exposed_fields": exposed,
                        }
                    ],
                )
            return passed(
                ctx,
                "none of the explicitly forbidden response fields were present",
                evidence=evidence,
                assertions=[
                    {
                        "assertion": "forbidden_fields_absent",
                        "expected": True,
                        "observed": True,
                        "checked_fields": forbidden,
                    }
                ],
            )

        signals = body_sensitive_signals(observation)
        debug_paths = _debug_paths(parsed)

        if signals or debug_paths:
            severity = Severity.HIGH if any(
                item.startswith("pii:") for item in signals
            ) else Severity.MEDIUM
            reason_parts = []
            if signals:
                reason_parts.append("sensitive key or PII markers were present")
            if debug_paths:
                reason_parts.append("debug-like fields were present")
            return potential(
                ctx,
                "the JSON response contains sensitive or diagnostic markers",
                severity=severity,
                impact=(
                    "Responses may expose identifiers, contact data, payment data, or "
                    "internal implementation details."
                ),
                recommendation=(
                    "Confirm which fields are required by the client and remove the "
                    "rest. Re-test with an explicit forbidden-field policy."
                ),
                evidence=evidence,
                assertions=[
                    {
                        "assertion": "sensitive_fields_reviewed",
                        "signals": signals[:20],
                        "debug_fields": debug_paths[:20],
                    }
                ],
                reason="; ".join(reason_parts) or None,
            )

        return passed(
            ctx,
            "no sensitive-key, PII, or debug markers were observed in the JSON response",
            evidence=evidence,
        )
