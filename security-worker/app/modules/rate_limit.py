"""Bounded rate-limit observation.

The worker sends only a few paced requests. A lack of throttling in this small
sample is never reported as a vulnerability or as proof that rate limiting is
absent.
"""

from __future__ import annotations

from ._common import (
    http_failure_outcome,
    header_present,
    inconclusive,
    metadata_bool,
    passed,
)
from .base import ModuleOutcome, SecurityModule

_RATE_LIMIT_HEADERS = (
    "ratelimit-limit",
    "ratelimit-remaining",
    "ratelimit-reset",
    "x-ratelimit-limit",
    "x-ratelimit-remaining",
    "retry-after",
)


class RateLimitModule(SecurityModule):
    key = "rate_limit"
    category = "Rate Limiting"
    owasp = "API4:2023 Unrestricted Resource Consumption"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_rate_limit"):
            return False, "rate-limit observation disabled by job metadata"
        if ctx.api.method.upper() not in {"GET", "HEAD"}:
            return False, "rate-limit observation only runs against read-only methods"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        attempts = min(3, ctx.http.budget.remaining)
        if attempts <= 0:
            return inconclusive(
                ctx,
                "no request budget remained for a rate-limit observation",
                reason="per-job request budget exhausted before the module ran",
            )

        observations = []
        try:
            for _ in range(attempts):
                observations.append(ctx.get())
                ctx.check_cancelled()
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence = [
            ctx.evidence_for(
                observation,
                evidence_type="rate_limit_sample",
                assertions=[
                    {
                        "assertion": "status_observed",
                        "status": observation.status_code,
                    }
                ],
            )
            for observation in observations
        ]

        throttled = [
            item
            for item in observations
            if item.status_code == 429
            or (
                item.status_code == 503
                and header_present(item, "retry-after")
            )
        ]
        if throttled:
            return passed(
                ctx,
                "throttling was observed within the small paced sample",
                evidence=evidence,
            )

        header_evidence = [
            name
            for name in _RATE_LIMIT_HEADERS
            if any(header_present(item, name) for item in observations)
        ]
        if header_evidence:
            return passed(
                ctx,
                "rate-limit response metadata was present",
                evidence=evidence,
                assertions=[
                    {
                        "assertion": "rate_limit_headers_present",
                        "headers": header_evidence,
                    }
                ],
            )

        if any(item.is_auth_denied for item in observations):
            return inconclusive(
                ctx,
                "requests were denied before rate limiting could be observed",
                reason="401/403 responses do not demonstrate rate-limit behaviour",
                evidence=evidence,
            )

        if all(item.is_success for item in observations):
            return inconclusive(
                ctx,
                "three paced requests did not trigger throttling; this is not proof "
                "that rate limiting is absent",
                reason=(
                    "a small read-only sample cannot establish the presence or absence "
                    "of rate limiting"
                ),
                evidence=evidence,
            )

        return inconclusive(
            ctx,
            "rate-limit observation was inconclusive",
            reason="responses did not show throttling or rate-limit metadata",
            evidence=evidence,
        )
