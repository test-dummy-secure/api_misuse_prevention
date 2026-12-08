"""Job and result contracts.

The public contract is intentionally explicit. Optional extension fields are
additive and safe to ignore by older consumers.
"""

from __future__ import annotations

import re
from datetime import datetime, timezone
from enum import Enum
from typing import Any

from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator
from urllib.parse import urlsplit

from .scope import ScopeViolation, parse_allow_hosts


class Status(str, Enum):
    PENDING = "Pending"
    RUNNING = "Running"
    PASSED = "Passed"
    FAILED = "Failed"
    INCONCLUSIVE = "Inconclusive"
    BLOCKED = "Blocked"
    NOT_APPLICABLE = "Not Applicable"
    NOT_TESTED = "Not Tested"


class FindingClassification(str, Enum):
    VERIFIED = "Verified Vulnerability"
    POTENTIAL = "Potential Vulnerability"
    CONFIGURATION = "Configuration Weakness"
    INFORMATIONAL = "Informational"
    INCONCLUSIVE = "Inconclusive"


class Severity(str, Enum):
    CRITICAL = "Critical"
    HIGH = "High"
    MEDIUM = "Medium"
    LOW = "Low"
    INFORMATIONAL = "Informational"


def utc_now() -> datetime:
    return datetime.now(timezone.utc)


class Approval(BaseModel):
    model_config = ConfigDict(extra="ignore")

    approved: bool = False
    approved_by: str | None = None
    approval_id: str | None = None
    approved_at: datetime | str | None = None
    note: str | None = None


class ApiSpec(BaseModel):
    model_config = ConfigDict(extra="ignore")

    id: str | int | None = None
    method: str = "GET"
    url: str
    path: str | None = None
    headers: dict[str, str] = Field(default_factory=dict)
    secondary_headers: dict[str, str] = Field(default_factory=dict)
    forbidden_headers: dict[str, str] = Field(default_factory=dict)
    auth_context: str | dict[str, Any] | None = None
    metadata: dict[str, Any] = Field(default_factory=dict)

    @field_validator("method")
    @classmethod
    def _validate_method(cls, value: str) -> str:
        normalised = value.strip().upper()
        if not normalised or not re.fullmatch(r"[A-Z]+", normalised):
            raise ValueError("api.method must be an HTTP method token")
        return normalised

    @field_validator("url")
    @classmethod
    def _validate_url(cls, value: str) -> str:
        value = value.strip()
        if not value or any(char in value for char in "\r\n\t "):
            raise ValueError("api.url must be an absolute URL without whitespace")
        try:
            parsed = urlsplit(value)
            port = parsed.port
        except ValueError as exc:
            raise ValueError("api.url could not be parsed") from exc
        if parsed.scheme.lower() not in {"http", "https"} or not parsed.hostname:
            raise ValueError("api.url must be an absolute http(s) URL")
        if parsed.username or parsed.password:
            raise ValueError("credentials in api.url are not allowed")
        if port is not None and not 1 <= port <= 65535:
            raise ValueError("api.url has an invalid port")
        return value


class TestSpec(BaseModel):
    model_config = ConfigDict(extra="ignore")

    key: str
    category: str
    owasp: str | None = None
    applicability: dict[str, Any] = Field(default_factory=dict)

    @field_validator("key", "category")
    @classmethod
    def _non_empty(cls, value: str) -> str:
        value = value.strip()
        if not value:
            raise ValueError("test key/category must not be empty")
        return value


class Scope(BaseModel):
    model_config = ConfigDict(extra="ignore")

    allow_hosts: list[str] = Field(min_length=1)
    approved_environments: list[str] = Field(default_factory=list)
    rate_limit_per_second: float = Field(default=2.0, ge=0.1, le=100.0)
    timeout_seconds: float = Field(default=15.0, ge=1.0, le=600.0)
    max_requests: int = Field(default=20, ge=1, le=500)
    require_explicit_approval: bool = True
    # Optional safety escape hatch for authorized local HTTP targets.
    allow_http: bool = False

    @field_validator("allow_hosts")
    @classmethod
    def _validate_allow_hosts(cls, value: list[str]) -> list[str]:
        try:
            parsed = parse_allow_hosts(value)
        except ScopeViolation as exc:
            raise ValueError(str(exc)) from exc
        formatted: list[str] = []
        for host, port in parsed:
            base = f"[{host}]" if ":" in host else host
            formatted.append(f"{base}:{port}" if port else base)
        return formatted

    @field_validator("approved_environments")
    @classmethod
    def _normalise_environments(cls, value: list[str]) -> list[str]:
        result: list[str] = []
        for item in value:
            normalised = item.strip().lower()
            if normalised and normalised not in result:
                result.append(normalised)
        return result


class Job(BaseModel):
    model_config = ConfigDict(extra="ignore")

    assessment_run_id: str | int
    assessment_result_id: str | int
    assessment_api_item_id: str | int | None = None
    api: ApiSpec
    test: TestSpec
    scope: Scope
    credentials_ref: str | None = None
    mode: str = "active-authorized"
    environment: str | None = None
    approval: Approval | None = None

    @model_validator(mode="before")
    @classmethod
    def _normalise_approval(cls, data: Any) -> Any:
        if not isinstance(data, dict):
            return data
        data = dict(data)
        approval = data.get("approval")
        if isinstance(approval, bool):
            data["approval"] = {"approved": approval}
        elif isinstance(approval, str) and approval.lower() in {"true", "yes", "approved"}:
            data["approval"] = {"approved": True}
        elif approval is None:
            for alias in ("explicit_approval", "approved", "is_approved"):
                value = data.get(alias)
                if isinstance(value, bool):
                    data["approval"] = {"approved": value}
                    break
        return data

    @property
    def explicitly_approved(self) -> bool:
        return bool(self.approval and self.approval.approved)

    @property
    def environment_name(self) -> str | None:
        if self.environment and self.environment.strip():
            return self.environment.strip()
        raw = self.api.metadata.get("environment")
        return raw.strip() if isinstance(raw, str) and raw.strip() else None

    @property
    def auth_scheme(self) -> str:
        scheme: str | None = None
        if isinstance(self.api.auth_context, str):
            candidate = self.api.auth_context.strip().lower()
            if candidate in {"bearer", "basic", "raw"}:
                scheme = candidate
        elif isinstance(self.api.auth_context, dict):
            candidate = self.api.auth_context.get("scheme")
            if isinstance(candidate, str):
                scheme = candidate.strip().lower()
        metadata_scheme = self.api.metadata.get("auth_scheme")
        if isinstance(metadata_scheme, str) and metadata_scheme.strip():
            scheme = metadata_scheme.strip().lower()
        return scheme or "bearer"

    def credential_refs(self) -> list[str]:
        refs: list[str] = []
        if isinstance(self.credentials_ref, str) and self.credentials_ref:
            refs.append(self.credentials_ref)
        for key, value in self.api.metadata.items():
            if key.endswith("_credentials_ref") and isinstance(value, str) and value:
                if value not in refs:
                    refs.append(value)
        return refs


class Evidence(BaseModel):
    model_config = ConfigDict(extra="ignore")

    type: str
    request_redacted: dict[str, Any] | str | None = None
    response_redacted: dict[str, Any] | str | None = None
    assertions: list[dict[str, Any]] = Field(default_factory=list)
    metadata: dict[str, Any] = Field(default_factory=dict)


class Result(BaseModel):
    model_config = ConfigDict(extra="ignore")

    assessment_run_id: str | int
    assessment_result_id: str | int
    assessment_api_item_id: str | int | None = None
    status: Status
    finding_classification: FindingClassification
    severity: Severity
    summary: str
    impact: str = ""
    recommendation: str = ""
    evidence: list[Evidence] = Field(default_factory=list)
    started_at: datetime
    finished_at: datetime
    requests_sent: int = Field(default=0, ge=0)
    # Additive fields for operator context; safe for older consumers to ignore.
    test_key: str | None = None
    test_name: str | None = None
    test_description: str | None = None
    owasp_refs: list[str] = Field(default_factory=list)
    reason: str | None = None
