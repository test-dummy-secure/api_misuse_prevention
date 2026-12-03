"""Read-only business-logic invariant evaluation.

Only invariants explicitly supplied in job metadata are checked. The module
does not invent business rules, perform state transitions, or claim a Verified
business-logic flaw from an operator-declared rule alone.
"""

from __future__ import annotations

from typing import Any

from ..models import Severity
from ._common import (
    get_json_path,
    http_failure_outcome,
    inconclusive,
    is_meaningful,
    metadata_bool,
    not_applicable,
    passed,
    potential,
)
from .base import ModuleOutcome, SecurityModule


def _invariants(ctx) -> list[dict[str, Any]]:
    raw = ctx.metadata.get("read_only_invariants")
    if raw is None:
        raw = ctx.metadata.get("business_logic_invariants")
    if isinstance(raw, dict):
        raw = [raw]
    if not isinstance(raw, list):
        return []
    result: list[dict[str, Any]] = []
    for item in raw:
        if isinstance(item, dict):
            field = item.get("field") or item.get("path")
            operator = item.get("operator") or item.get("op")
            if isinstance(field, str) and isinstance(operator, str) and field.strip():
                entry = dict(item)
                entry["field"] = field.strip()
                entry["operator"] = operator.strip().lower()
                result.append(entry)
    return result


def _evaluate(item: dict[str, Any], parsed: Any) -> tuple[str, str]:
    """Return (state, detail) where state is pass, fail, or unknown."""
    operator = item["operator"]
    field = item["field"]
    found, actual = get_json_path(parsed, field)
    expected = item.get("value")

    if operator in {"absent", "not_present", "missing"}:
        if not found or not is_meaningful(actual):
            return "pass", f"{field} is absent"
        return "fail", f"{field} is present"

    if operator in {"present", "exists", "required"}:
        if found and is_meaningful(actual):
            return "pass", f"{field} is present"
        return "fail", f"{field} is missing or empty"

    if not found or not is_meaningful(actual):
        return "unknown", f"{field} is missing or empty"

    if operator in {"equals", "equal", "eq"}:
        return ("pass" if actual == expected else "fail", f"{field} equality")
    if operator in {"not_equals", "ne"}:
        return ("pass" if actual != expected else "fail", f"{field} inequality")

    if operator in {"min", "minimum", "gte", "at_least"}:
        try:
            ok = float(actual) >= float(expected)
        except (TypeError, ValueError):
            return "unknown", f"{field} is not numeric"
        return ("pass" if ok else "fail", f"{field} minimum")

    if operator in {"max", "maximum", "lte", "at_most"}:
        try:
            ok = float(actual) <= float(expected)
        except (TypeError, ValueError):
            return "unknown", f"{field} is not numeric"
        return ("pass" if ok else "fail", f"{field} maximum")

    if operator in {"non_negative", "positive"}:
        try:
            ok = float(actual) >= 0
        except (TypeError, ValueError):
            return "unknown", f"{field} is not numeric"
        return ("pass" if ok else "fail", f"{field} sign")

    if operator in {"min_length", "max_length"}:
        try:
            size = len(actual)
        except TypeError:
            return "unknown", f"{field} has no length"
        threshold = int(expected)
        ok = size >= threshold if operator == "min_length" else size <= threshold
        return ("pass" if ok else "fail", f"{field} length")

    if operator in {"contains", "includes"}:
        try:
            ok = expected in actual
        except TypeError:
            return "unknown", f"{field} is not a container"
        return ("pass" if ok else "fail", f"{field} content")

    if operator in {"not_contains", "excludes"}:
        try:
            ok = expected not in actual
        except TypeError:
            return "unknown", f"{field} is not a container"
        return ("pass" if ok else "fail", f"{field} content")

    if operator in {"one_of", "in"}:
        options = expected if isinstance(expected, list) else [expected]
        return ("pass" if actual in options else "fail", f"{field} allowed set")

    if operator in {"type", "is_type"}:
        expected_type = str(expected).strip().lower()
        actual_type = (
            "null"
            if actual is None
            else "boolean"
            if isinstance(actual, bool)
            else "number"
            if isinstance(actual, (int, float))
            else "string"
            if isinstance(actual, str)
            else "array"
            if isinstance(actual, list)
            else "object"
            if isinstance(actual, dict)
            else type(actual).__name__
        )
        return ("pass" if actual_type == expected_type else "fail", f"{field} type")

    return "unknown", f"unsupported operator {operator!r}"


class BusinessLogicModule(SecurityModule):
    key = "business_logic"
    category = "Business Logic"
    owasp = "API6:2023 Unrestricted Access to Sensitive Business Flows"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_business_logic"):
            return False, "business logic checks disabled by job metadata"
        if ctx.api.method.upper() != "GET":
            return False, "business logic invariants are only evaluated on GET responses"
        if not _invariants(ctx):
            return False, "no explicit read_only_invariants were supplied"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        invariants = _invariants(ctx)
        if not invariants:
            return not_applicable(ctx, "no explicit read-only invariants were supplied")

        try:
            observation = ctx.get(use_primary=ctx.primary_credential_available)
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence = [ctx.evidence_for(observation)]

        if not observation.is_success:
            return inconclusive(
                ctx,
                "business-logic invariants require a successful response",
                reason=f"status {observation.status_code}",
                evidence=evidence,
            )
        if not observation.is_json:
            return not_applicable(ctx, "business-logic invariants require a JSON response")

        parsed = observation.json_body()
        if parsed is None:
            return inconclusive(
                ctx,
                "the response could not be parsed as JSON for invariant evaluation",
                evidence=evidence,
            )

        passes: list[str] = []
        failures: list[dict[str, Any]] = []
        unknowns: list[dict[str, str]] = []

        for item in invariants:
            name = str(item.get("name") or item.get("description") or item["field"])
            state, detail = _evaluate(item, parsed)
            record = {
                "name": name,
                "field": item["field"],
                "operator": item["operator"],
                "detail": detail,
            }
            if state == "pass":
                passes.append(name)
            elif state == "fail":
                failures.append(record)
            else:
                unknowns.append(record)

        assertions = [
            {
                "assertion": "read_only_invariants",
                "passed": passes,
                "failed": failures,
                "unknown": unknowns,
            }
        ]

        if failures:
            return potential(
                ctx,
                "one or more explicit read-only business invariants were not met",
                severity=Severity.MEDIUM,
                impact=(
                    "Callers may be able to observe states that violate the documented "
                    "business rules."
                ),
                recommendation=(
                    "Confirm the invariant with the business owner and enforce it "
                    "server-side before returning the response."
                ),
                evidence=evidence,
                assertions=assertions,
                reason="operator-declared invariants require manual business confirmation",
            )

        if unknowns:
            return inconclusive(
                ctx,
                "some read-only invariants could not be evaluated from the response",
                reason="required fields were missing, empty, or of an unexpected type",
                evidence=evidence,
                assertions=assertions,
            )

        return passed(
            ctx,
            "all explicit read-only business invariants were satisfied",
            evidence=evidence,
            assertions=assertions,
        )
