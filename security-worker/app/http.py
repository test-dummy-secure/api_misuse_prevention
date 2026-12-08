"""Bounded, read-only HTTP execution with rate limiting and cancellation."""

from __future__ import annotations

import json
import logging
import time
from dataclasses import dataclass, field
from typing import Any, Callable, Mapping

import httpx

from .config import Settings
from .models import Job
from .redaction import Redactor
from .safety import is_read_only_method
from .scope import scope_violation_reason


class WorkerHttpError(RuntimeError):
    """Base class for controlled HTTP-layer failures."""


class Cancelled(WorkerHttpError):
    pass


class BudgetExhausted(WorkerHttpError):
    pass


class JobDeadlineExceeded(WorkerHttpError):
    pass


class UnsafeRequest(WorkerHttpError):
    pass


class OutOfScope(WorkerHttpError):
    pass


class RawCredentialHeader(WorkerHttpError):
    pass


class RateLimiter:
    def __init__(self, per_second: float) -> None:
        self._minimum_interval = 1.0 / per_second
        self._last_started = 0.0

    def wait(self, cancel_check: Callable[[], None]) -> None:
        now = time.monotonic()
        delay = self._last_started + self._minimum_interval - now
        while delay > 0:
            cancel_check()
            time.sleep(min(delay, 0.5))
            delay = self._last_started + self._minimum_interval - time.monotonic()
        cancel_check()
        self._last_started = time.monotonic()


@dataclass
class RequestBudget:
    maximum: int
    sent: int = 0

    @property
    def remaining(self) -> int:
        return max(0, self.maximum - self.sent)

    def consume(self) -> None:
        if self.sent >= self.maximum:
            raise BudgetExhausted("per-job request budget exhausted")
        self.sent += 1


@dataclass
class HttpObservation:
    method: str
    url: str
    status_code: int
    headers: dict[str, str] = field(default_factory=dict)
    set_cookie_headers: list[str] = field(default_factory=list)
    text: str = ""
    truncated: bool = False
    elapsed_ms: float = 0.0
    request_redacted: dict[str, Any] = field(default_factory=dict)
    response_redacted: dict[str, Any] = field(default_factory=dict)

    def header(self, name: str, default: str = "") -> str:
        lowered = name.lower()
        for key, value in self.headers.items():
            if key.lower() == lowered:
                return value
        return default

    @property
    def content_type(self) -> str:
        return self.header("content-type", "").lower()

    @property
    def is_success(self) -> bool:
        return 200 <= self.status_code < 300

    @property
    def is_auth_denied(self) -> bool:
        return self.status_code in {401, 403}

    @property
    def is_redirect(self) -> bool:
        return 300 <= self.status_code < 400

    @property
    def is_server_error(self) -> bool:
        return 500 <= self.status_code < 600

    @property
    def is_json(self) -> bool:
        content_type = self.content_type
        return "application/json" in content_type or "+json" in content_type

    def json_body(self) -> Any | None:
        if not self.is_json or not self.text:
            return None
        try:
            return json.loads(self.text)
        except (TypeError, ValueError):
            return None


class SafeHttpClient:
    """A single-job read-only HTTP client.

    Redirects are never followed. Each request is checked against the host
    allowlist, the job deadline, the cancellation key, and the request budget.
    Response bodies are truncated at the configured byte cap.
    """

    def __init__(
        self,
        job: Job,
        settings: Settings,
        budget: RequestBudget,
        rate_limiter: RateLimiter,
        redactor: Redactor,
        cancel_check: Callable[[], None],
        logger: logging.Logger,
    ) -> None:
        self.job = job
        self.settings = settings
        self.budget = budget
        self.rate_limiter = rate_limiter
        self.redactor = redactor
        self.cancel_check = cancel_check
        self.logger = logger
        self.deadline = time.monotonic() + settings.max_job_duration_seconds
        self._client = httpx.Client(
            follow_redirects=False,
            verify=settings.verify_tls,
            trust_env=False,
            limits=httpx.Limits(max_connections=1, max_keepalive_connections=0),
            headers={
                "User-Agent": settings.user_agent,
                "Accept": "*/*",
            },
        )

    def close(self) -> None:
        self._client.close()

    def _check_before_request(self) -> None:
        self.cancel_check()
        if time.monotonic() > self.deadline:
            raise JobDeadlineExceeded("per-job duration limit exceeded")

    def request(
        self,
        method: str,
        url: str,
        *,
        headers: Mapping[str, str] | None = None,
        params: Mapping[str, Any] | None = None,
        json_body: Any = None,
        data: Mapping[str, Any] | None = None,
        content: bytes | str | None = None,
        include_api_headers: bool = True,
    ) -> HttpObservation:
        method = method.strip().upper()
        if not is_read_only_method(method):
            raise UnsafeRequest(
                f"method {method!r} may change state and is disabled by policy"
            )

        self._check_before_request()
        violation = scope_violation_reason(url, self.job.scope.allow_hosts)
        if violation:
            raise OutOfScope(violation)

        merged_headers = dict(self.job.api.headers or {}) if include_api_headers else {}
        merged_headers.update(dict(headers or {}))

        request = self._client.build_request(
            method,
            url,
            headers=merged_headers,
            params=dict(params or {}),
            json=json_body,
            data=dict(data or {}) if data is not None else None,
            content=content,
            timeout=httpx.Timeout(self.job.scope.timeout_seconds),
        )

        # The final URL may include query parameters; re-check the host.
        final_url = str(request.url)
        violation = scope_violation_reason(final_url, self.job.scope.allow_hosts)
        if violation:
            raise OutOfScope(violation)

        self.rate_limiter.wait(self.cancel_check)
        self._check_before_request()
        self.budget.consume()

        request_redacted = self.redactor.redact_request(
            method,
            final_url,
            request.headers.multi_items(),
            request.content,
            body_truncated=len(request.content or b"") > 8192,
        )

        started = time.monotonic()
        try:
            response = self._client.send(request, stream=True, follow_redirects=False)
        except httpx.TimeoutException as exc:
            raise WorkerHttpError("request timed out") from exc
        except httpx.HTTPError as exc:
            raise WorkerHttpError(
                f"request failed: {type(exc).__name__}"
            ) from exc

        try:
            status_code = response.status_code
            response_headers = dict(response.headers)
            set_cookie_headers = response.headers.get_list("set-cookie")
            encoding = response.encoding or "utf-8"
            chunks: list[bytes] = []
            total = 0
            truncated = False
            try:
                for chunk in response.iter_bytes():
                    if not chunk:
                        continue
                    remaining = self.settings.max_response_bytes - total
                    if remaining <= 0:
                        truncated = True
                        break
                    if len(chunk) > remaining:
                        chunks.append(chunk[:remaining])
                        total += remaining
                        truncated = True
                        break
                    chunks.append(chunk)
                    total += len(chunk)
            except httpx.HTTPError as exc:
                raise WorkerHttpError(
                    f"response read failed: {type(exc).__name__}"
                ) from exc
        finally:
            response.close()

        elapsed_ms = (time.monotonic() - started) * 1000.0
        text = b"".join(chunks).decode(encoding, errors="replace")
        response_redacted = self.redactor.redact_response(
            status_code,
            response_headers,
            text,
            truncated=truncated,
        )

        return HttpObservation(
            method=method,
            url=final_url,
            status_code=status_code,
            headers=response_headers,
            set_cookie_headers=set_cookie_headers,
            text=text,
            truncated=truncated,
            elapsed_ms=elapsed_ms,
            request_redacted=request_redacted,
            response_redacted=response_redacted,
        )
