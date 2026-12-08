"""Per-test execution context passed to security modules."""

from __future__ import annotations

import logging
from typing import Any, Mapping

from .credentials import CredentialError, CredentialStore
from .http import HttpObservation, RawCredentialHeader, SafeHttpClient
from .models import Evidence, Job
from .redaction import Redactor, is_sensitive_key
from .safety import SYNTHETIC_TOKEN_PREFIX


class TestContext:
    def __init__(
        self,
        *,
        job: Job,
        http: SafeHttpClient,
        credentials: CredentialStore,
        redactor: Redactor,
        logger: logging.Logger,
    ) -> None:
        self.job = job
        self.http = http
        self.credentials = credentials
        self.redactor = redactor
        self.logger = logger

    @property
    def api(self):
        return self.job.api

    @property
    def metadata(self) -> dict[str, Any]:
        return self.job.api.metadata

    @property
    def scope(self):
        return self.job.scope

    @property
    def requests_sent(self) -> int:
        return self.http.budget.sent

    @property
    def primary_credential_available(self) -> bool:
        return bool(self.job.credentials_ref) or bool(getattr(self.job.api, "headers", None))

    def check_cancelled(self) -> None:
        self.http.cancel_check()

    def auth_header_name(self) -> str:
        for key in ("auth_header_name", "auth_header"):
            value = self.metadata.get(key)
            if isinstance(value, str) and value.strip():
                name = value.strip()
                if any(char in name for char in "\r\n:"):
                    raise CredentialError("invalid auth_header_name metadata value")
                return name
        return "Authorization"

    def synthetic_bearer_header(self, token: str) -> dict[str, str]:
        if not token.startswith(SYNTHETIC_TOKEN_PREFIX):
            raise CredentialError("only synthetic sectest- tokens may be supplied directly")
        return {self.auth_header_name(): f"Bearer {token}"}

    def _guard_raw_headers(self, headers: Mapping[str, Any]) -> None:
        for name, value in headers.items():
            if not is_sensitive_key(str(name)):
                continue
            text_value = "" if value is None else str(value)
            if SYNTHETIC_TOKEN_PREFIX in text_value and "\n" not in text_value:
                continue
            raise RawCredentialHeader(
                f"raw credential header {name!r} is not allowed; use credentials_ref"
            )

    def request(
        self,
        method: str | None = None,
        url: str | None = None,
        *,
        headers: Mapping[str, Any] | None = None,
        params: Mapping[str, Any] | None = None,
        json_body: Any = None,
        data: Mapping[str, Any] | None = None,
        content: bytes | str | None = None,
        credential_ref: str | None = None,
        auth_scheme: str | None = None,
        use_primary: bool = False,
        use_secondary: bool = False,
        use_forbidden: bool = False,
    ) -> HttpObservation:
        selected_headers: dict[str, str] = {
            str(key): str(value) for key, value in (headers or {}).items()
        }
        self._guard_raw_headers(selected_headers)

        include_api_headers = True

        if use_primary:
            # Primary auth may be injected as explicit request headers by orchestrator,
            # or provided as an env-backed credential reference.
            if self.job.credentials_ref:
                credential_ref = self.job.credentials_ref
            elif not getattr(self.job.api, "headers", None):
                raise CredentialError("this test requires a primary credential, but none was supplied")
            # When primary headers were injected by orchestrator, they are merged by
            # the HTTP client by default. No extra action needed here.

        if use_secondary:
            # Use ONLY secondary identity headers for this probe.
            include_api_headers = False
            selected_headers = {}
            sec = getattr(self.job.api, "secondary_headers", None) or {}
            for k, v in sec.items():
                selected_headers[str(k)] = str(v)

        if use_forbidden:
            # Use ONLY forbidden/low-privilege identity headers for this probe.
            include_api_headers = False
            selected_headers = {}
            forb = getattr(self.job.api, "forbidden_headers", None) or {}
            for k, v in forb.items():
                selected_headers[str(k)] = str(v)

        if credential_ref:
            name, value = self.credentials.header(
                credential_ref,
                auth_scheme or self.job.auth_scheme,
                self.auth_header_name(),
            )
            for existing in selected_headers:
                if existing.lower() == name.lower():
                    raise RawCredentialHeader(
                        f"header {name!r} was supplied raw while a credential reference was used"
                    )
            selected_headers[name] = value

        return self.http.request(
            method or self.job.api.method,
            url or self.job.api.url,
            headers=selected_headers,
            params=params,
            json_body=json_body,
            data=data,
            content=content,
            include_api_headers=include_api_headers,
        )

    def get(self, url: str | None = None, **kwargs: Any) -> HttpObservation:
        return self.request("GET", url, **kwargs)

    def head(self, url: str | None = None, **kwargs: Any) -> HttpObservation:
        return self.request("HEAD", url, **kwargs)

    def evidence_for(
        self,
        observation: HttpObservation,
        *,
        evidence_type: str = "http_exchange",
        assertions: list[dict[str, Any]] | None = None,
        metadata: dict[str, Any] | None = None,
    ) -> Evidence:
        redacted_assertions = [
            self.redactor.redact_json(item) for item in (assertions or [])
        ]
        return Evidence(
            type=evidence_type,
            request_redacted=observation.request_redacted,
            response_redacted=observation.response_redacted,
            assertions=redacted_assertions,
            metadata=self.redactor.redact_json(metadata or {}),
        )
