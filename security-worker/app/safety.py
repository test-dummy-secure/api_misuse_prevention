"""Fail-closed safety policy evaluated before any module runs."""

from __future__ import annotations

from collections.abc import Mapping
from typing import Any

from .credentials import is_secret_ref
from .models import Job
from .redaction import is_sensitive_key
from .scope import (
    ScopeViolation,
    is_environment_approved,
    scope_violation_reason,
    sensitive_url_parameters,
    url_parts,
)

READ_ONLY_METHODS = frozenset({"GET", "HEAD", "OPTIONS"})
SYNTHETIC_TOKEN_PREFIX = "sectest-"

_METADATA_SECRET_KEYS = {
    "authorization",
    "credential",
    "credentials",
    "password",
    "passwd",
    "secret",
    "secrets",
    "token",
    "access_token",
    "refresh_token",
    "api_key",
    "apikey",
}


def is_read_only_method(method: str) -> bool:
    return method.strip().upper() in READ_ONLY_METHODS


def _non_empty(value: Any) -> bool:
    if value is None:
        return False
    if isinstance(value, str):
        return bool(value.strip())
    if isinstance(value, (list, tuple, set, dict)):
        return bool(value)
    return bool(value)


def _header_items(headers: Any) -> list[tuple[str, Any]]:
    if isinstance(headers, Mapping):
        return [(str(k), v) for k, v in headers.items()]
    if isinstance(headers, list):
        pairs: list[tuple[str, Any]] = []
        for item in headers:
            if isinstance(item, (list, tuple)) and len(item) == 2:
                pairs.append((str(item[0]), item[1]))
        return pairs
    return []


def _raw_secret_issues_in_mapping(value: Any, path: str) -> list[str]:
    issues: list[str] = []
    if not isinstance(value, Mapping):
        return issues
    for key, item in value.items():
        key_text = str(key)
        lowered = key_text.lower()
        if lowered.endswith("_ref"):
            if _non_empty(item) and not is_secret_ref(item):
                issues.append(f"{path}.{key_text} must use secret:env:NAME")
            continue
        if is_sensitive_key(key_text) and _non_empty(item):
            issues.append(f"raw credential-like field at {path}.{key_text} is not allowed")
            continue
        if isinstance(item, Mapping):
            issues.extend(_raw_secret_issues_in_mapping(item, f"{path}.{key_text}"))
    return issues


def raw_secret_issues(job: Job) -> list[str]:
    issues: list[str] = []

    for key in ("headers", "request_headers"):
        for name, value in _header_items(job.api.metadata.get(key)):
            if is_sensitive_key(name) and _non_empty(value):
                issues.append(
                    f"raw credential header {name!r} in api.metadata.{key} is not allowed; "
                    "use credentials_ref"
                )

    for key in _METADATA_SECRET_KEYS:
        if key in job.api.metadata and _non_empty(job.api.metadata[key]):
            issues.append(
                f"raw credential-like field api.metadata.{key} is not allowed; "
                "use credentials_ref"
            )

    if isinstance(job.api.auth_context, dict):
        issues.extend(
            _raw_secret_issues_in_mapping(job.api.auth_context, "api.auth_context")
        )
    elif isinstance(job.api.auth_context, str):
        lowered = job.api.auth_context.strip().lower()
        if lowered.startswith(("bearer ", "basic ")) or len(job.api.auth_context) > 120:
            issues.append(
                "api.auth_context appears to contain a raw credential; use credentials_ref"
            )

    for name in sensitive_url_parameters(job.api.url):
        issues.append(f"raw credential-like query parameter {name!r} in api.url is not allowed")

    query = job.api.metadata.get("query")
    if isinstance(query, Mapping):
        for name, value in query.items():
            if is_sensitive_key(str(name)) and _non_empty(value):
                issues.append(
                    f"raw credential-like query parameter {name!r} in api.metadata.query "
                    "is not allowed"
                )

    for ref in job.credential_refs():
        if not is_secret_ref(ref):
            issues.append("credential references must use secret:env:NAME")

    return list(dict.fromkeys(issues))


def validate_job_safety(job: Job) -> list[str]:
    """Return all reasons the job must be blocked. Empty list means allowed."""
    reasons: list[str] = []

    mode = job.mode.strip().lower()
    if mode not in {"active-authorized", "passive", "metadata"}:
        reasons.append(
            "unsupported mode; this worker only runs explicitly authorized active or passive jobs"
        )

    # Metadata mode performs no target traffic. The runner additionally rejects
    # metadata mode unless the selected module is explicitly metadata-only.
    metadata_only = mode == "metadata"

    if not metadata_only:
        if job.scope.require_explicit_approval and not job.explicitly_approved:
            reasons.append("explicit approval is required but the job has no approval flag")

        environment = job.environment_name
        if not environment:
            reasons.append("job does not declare an environment")
        elif not is_environment_approved(environment, job.scope.approved_environments):
            reasons.append(
                f"environment {environment!r} is not in scope.approved_environments"
            )

        violation = scope_violation_reason(job.api.url, job.scope.allow_hosts)
        if violation:
            reasons.append(violation)

        try:
            scheme, _host, _port = url_parts(job.api.url)
            if scheme == "http" and not job.scope.allow_http:
                reasons.append(
                    "plain HTTP target is refused unless scope.allow_http is explicitly true"
                )
        except ScopeViolation as exc:
            reasons.append(str(exc))

        if not is_read_only_method(job.api.method):
            reasons.append(
                f"target method {job.api.method!r} may change state; only GET/HEAD/OPTIONS "
                "are permitted by this worker"
            )

    reasons.extend(raw_secret_issues(job))
    return list(dict.fromkeys(reasons))
