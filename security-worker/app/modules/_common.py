"""Shared helpers for security modules.

Keeping these helpers in one place makes module behavior easier to audit:
every finding is built through a small set of explicit constructors.
"""

from __future__ import annotations

import json
import re
from collections.abc import Mapping
from typing import Any

from ..context import TestContext
from ..credentials import CredentialError
from ..http import (
    BudgetExhausted,
    Cancelled,
    HttpObservation,
    JobDeadlineExceeded,
    OutOfScope,
    RawCredentialHeader,
    UnsafeRequest,
    WorkerHttpError,
)
from ..models import Evidence, FindingClassification, Severity, Status
from ..redaction import is_sensitive_key, pii_kinds
from .base import ModuleOutcome

_PATH_TOKEN_RE = re.compile(r"([A-Za-z0-9_\-]+)|\[(\d+)\]")

_SEVERITY_RANK = {
    Severity.INFORMATIONAL: 0,
    Severity.LOW: 1,
    Severity.MEDIUM: 2,
    Severity.HIGH: 3,
    Severity.CRITICAL: 4,
}

_SQL_ERROR_SIGNATURES = (
    "sql syntax",
    "sqlstate",
    "mysql_fetch",
    "mysqli",
    "pg_query",
    "postgresql",
    "ora-0",
    "odbc sql",
    "sqlite error",
    "unclosed quotation mark",
    "quoted string not properly terminated",
)

_STACK_TRACE_SIGNATURES = (
    "traceback (most recent call last)",
    "stack trace",
    "at java.",
    "at sun.",
    "werkzeug debugger",
    "django debug",
    "laravel/framework/src",
)


def max_severity(values: list[Severity]) -> Severity:
    if not values:
        return Severity.INFORMATIONAL
    return max(values, key=lambda item: _SEVERITY_RANK.get(item, 0))


def sanitized(ctx: TestContext, text: str) -> str:
    return ctx.redactor.redact_text(str(text))


def passed(
    ctx: TestContext,
    summary: str,
    *,
    evidence: list[Evidence] | None = None,
    assertions: list[dict[str, Any]] | None = None,
) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.PASSED,
        classification=FindingClassification.INFORMATIONAL,
        severity=Severity.INFORMATIONAL,
        summary=sanitized(ctx, summary),
        evidence=evidence or [],
        assertions=assertions or [],
    )


def inconclusive(
    ctx: TestContext,
    summary: str,
    *,
    reason: str | None = None,
    evidence: list[Evidence] | None = None,
    assertions: list[dict[str, Any]] | None = None,
) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.INCONCLUSIVE,
        classification=FindingClassification.INCONCLUSIVE,
        severity=Severity.INFORMATIONAL,
        summary=sanitized(ctx, summary),
        reason=sanitized(ctx, reason) if reason else None,
        evidence=evidence or [],
        assertions=assertions or [],
    )


def not_applicable(ctx: TestContext, reason: str) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.NOT_APPLICABLE,
        classification=FindingClassification.INFORMATIONAL,
        severity=Severity.INFORMATIONAL,
        summary=sanitized(ctx, reason),
        reason=sanitized(ctx, reason),
    )


def blocked(ctx: TestContext, reason: str) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.BLOCKED,
        classification=FindingClassification.INCONCLUSIVE,
        severity=Severity.INFORMATIONAL,
        summary=sanitized(ctx, reason),
        reason=sanitized(ctx, reason),
    )


def potential(
    ctx: TestContext,
    summary: str,
    *,
    severity: Severity,
    impact: str = "",
    recommendation: str = "",
    evidence: list[Evidence] | None = None,
    assertions: list[dict[str, Any]] | None = None,
    reason: str | None = None,
) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.FAILED,
        classification=FindingClassification.POTENTIAL,
        severity=severity,
        summary=sanitized(ctx, summary),
        impact=sanitized(ctx, impact) if impact else "",
        recommendation=sanitized(ctx, recommendation) if recommendation else "",
        evidence=evidence or [],
        assertions=assertions or [],
        reason=sanitized(ctx, reason) if reason else None,
    )


def verified(
    ctx: TestContext,
    summary: str,
    *,
    severity: Severity,
    impact: str = "",
    recommendation: str = "",
    evidence: list[Evidence] | None = None,
    assertions: list[dict[str, Any]] | None = None,
) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.FAILED,
        classification=FindingClassification.VERIFIED,
        severity=severity,
        summary=sanitized(ctx, summary),
        impact=sanitized(ctx, impact) if impact else "",
        recommendation=sanitized(ctx, recommendation) if recommendation else "",
        evidence=evidence or [],
        assertions=assertions or [],
    )


def configuration_finding(
    ctx: TestContext,
    summary: str,
    *,
    severity: Severity,
    impact: str = "",
    recommendation: str = "",
    evidence: list[Evidence] | None = None,
    assertions: list[dict[str, Any]] | None = None,
) -> ModuleOutcome:
    return ModuleOutcome(
        status=Status.FAILED,
        classification=FindingClassification.CONFIGURATION,
        severity=severity,
        summary=sanitized(ctx, summary),
        impact=sanitized(ctx, impact) if impact else "",
        recommendation=sanitized(ctx, recommendation) if recommendation else "",
        evidence=evidence or [],
        assertions=assertions or [],
    )


def http_failure_outcome(ctx: TestContext, exc: BaseException) -> ModuleOutcome:
    """Translate a controlled HTTP-layer failure into a conservative outcome."""
    name = type(exc).__name__
    detail = sanitized(ctx, str(exc)) if str(exc) else name

    if isinstance(exc, (OutOfScope, RawCredentialHeader, UnsafeRequest, CredentialError)):
        return blocked(ctx, f"blocked by safety policy: {detail}")
    if isinstance(exc, Cancelled):
        return inconclusive(ctx, "test cancelled before completion", reason=detail)
    if isinstance(exc, (BudgetExhausted, JobDeadlineExceeded)):
        return inconclusive(ctx, "request budget or job deadline reached", reason=detail)
    if isinstance(exc, WorkerHttpError):
        return inconclusive(ctx, "HTTP request failed; no vulnerability conclusion drawn", reason=detail)
    return inconclusive(ctx, "module could not complete", reason=f"{name}: {detail}")


def header_present(observation: HttpObservation, name: str) -> bool:
    lowered = name.lower()
    return any(key.lower() == lowered for key in observation.headers)


def header_value(observation: HttpObservation, name: str) -> str:
    lowered = name.lower()
    for key, value in observation.headers.items():
        if key.lower() == lowered:
            return str(value)
    return ""


def get_json_path(value: Any, path: str) -> tuple[bool, Any]:
    """Resolve a dotted path such as ``data.items[0].id``."""
    current = value
    matches = list(_PATH_TOKEN_RE.finditer(path))
    if not matches:
        return False, None
    for match in matches:
        key, index = match.groups()
        if key is not None:
            if not isinstance(current, Mapping) or key not in current:
                return False, None
            current = current[key]
        else:
            position = int(index)
            if not isinstance(current, list) or position >= len(current):
                return False, None
            current = current[position]
    return True, current


def is_meaningful(value: Any) -> bool:
    if value is None:
        return False
    if isinstance(value, str):
        return bool(value.strip())
    if isinstance(value, (list, tuple, set, dict)):
        return bool(value)
    return True


def json_sensitive_paths(value: Any, *, prefix: str = "", depth: int = 0) -> list[str]:
    """Return paths whose key names look sensitive and whose values are present."""
    if depth > 8:
        return []
    paths: list[str] = []
    if isinstance(value, Mapping):
        for key, item in value.items():
            key_text = str(key)
            path = f"{prefix}.{key_text}" if prefix else key_text
            if is_sensitive_key(key_text) and is_meaningful(item):
                paths.append(path)
            else:
                paths.extend(json_sensitive_paths(item, prefix=path, depth=depth + 1))
    elif isinstance(value, (list, tuple)):
        for index, item in enumerate(list(value)[:20]):
            paths.extend(
                json_sensitive_paths(item, prefix=f"{prefix}[{index}]", depth=depth + 1)
            )
    return paths


def body_sensitive_signals(observation: HttpObservation) -> list[str]:
    """Return coarse signals that a response contains sensitive material."""
    signals: list[str] = []
    if observation.is_json:
        parsed = observation.json_body()
        if parsed is not None:
            signals.extend(f"json_key:{path}" for path in json_sensitive_paths(parsed))
    signals.extend(f"pii:{kind}" for kind in sorted(pii_kinds(observation.text)))
    return list(dict.fromkeys(signals))


def response_has_marker(observation: HttpObservation, marker: str) -> bool:
    return bool(marker) and marker in observation.text


def has_sql_error_signature(text: str) -> bool:
    lowered = text.lower()
    return any(signature in lowered for signature in _SQL_ERROR_SIGNATURES)


def has_stack_trace_signature(text: str) -> bool:
    lowered = text.lower()
    return any(signature in lowered for signature in _STACK_TRACE_SIGNATURES)


def response_fingerprint(observation: HttpObservation) -> str:
    parsed = observation.json_body()
    if parsed is not None:
        try:
            return json.dumps(parsed, sort_keys=True, separators=(",", ":"))
        except (TypeError, ValueError):
            pass
    return observation.text.strip()


def metadata_list(ctx: TestContext, *names: str) -> list[str]:
    for name in names:
        value = ctx.metadata.get(name)
        if isinstance(value, list):
            return [str(item) for item in value if str(item).strip()]
        if isinstance(value, str) and value.strip():
            return [item.strip() for item in value.split(",") if item.strip()]
    return []


def metadata_bool(ctx: TestContext, *names: str, default: bool = False) -> bool:
    for name in names:
        value = ctx.metadata.get(name)
        if isinstance(value, bool):
            return value
        if isinstance(value, str) and value.strip().lower() in {"true", "yes", "1"}:
            return True
        if isinstance(value, str) and value.strip().lower() in {"false", "no", "0"}:
            return False
    return default


def first_metadata_string(ctx: TestContext, *names: str) -> str | None:
    for name in names:
        value = ctx.metadata.get(name)
        if isinstance(value, str) and value.strip():
            return value.strip()
    return None
