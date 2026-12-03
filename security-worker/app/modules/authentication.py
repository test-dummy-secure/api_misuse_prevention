"""Authentication enforcement checks (read-only)."""

from __future__ import annotations

import uuid

from ..models import Severity
from ._common import (
    body_sensitive_signals,
    first_metadata_string,
    http_failure_outcome,
    inconclusive,
    metadata_bool,
    passed,
    potential,
    verified,
    response_fingerprint,
)
from .base import ModuleOutcome, SecurityModule


class AuthenticationModule(SecurityModule):
    key = "authentication"
    category = "Authentication"
    owasp = "API2:2023 Broken Authentication"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_authentication", "skip_auth"):
            return False, "authentication checks disabled by job metadata"
        declared_required = metadata_bool(ctx, "auth_required", "authentication_required")
        probe_allowed = metadata_bool(ctx, "allow_synthetic_auth_probe")
        if not ctx.primary_credential_available and not declared_required:
            return False, (
                "no credentials_ref and the endpoint is not declared auth-required; "
                "cannot distinguish a public endpoint from a bypass"
            )
        if not ctx.primary_credential_available and not probe_allowed:
            return False, (
                "auth-required endpoint without credentials_ref: an authenticated "
                "baseline is required for a non-speculative authentication check"
            )
        return True, ""

    @staticmethod
    def _severity_for(signals: list[str]) -> Severity:
        if any(item.startswith("pii:") for item in signals):
            return Severity.HIGH
        if any(item.startswith("json_key:") for item in signals):
            return Severity.HIGH
        return Severity.MEDIUM

    def run(self, ctx) -> ModuleOutcome:
        evidence = []
        assertions: list[dict] = []
        auth_required = metadata_bool(ctx, "auth_required", "authentication_required")

        try:
            baseline = None
            if ctx.primary_credential_available:
                baseline = ctx.get(use_primary=True)
                evidence.append(
                    ctx.evidence_for(
                        baseline,
                        assertions=[
                            {
                                "assertion": "authenticated_baseline_succeeded",
                                "expected": True,
                                "observed": baseline.is_success,
                                "status": baseline.status_code,
                            }
                        ],
                    )
                )
                if not baseline.is_success:
                    return inconclusive(
                        ctx,
                        "authenticated baseline did not succeed; cannot judge authentication",
                        reason=f"baseline status {baseline.status_code}",
                        evidence=evidence,
                    )

            unauth = ctx.get()
            unauth_signals = body_sensitive_signals(unauth)
            evidence.append(
                ctx.evidence_for(
                    unauth,
                    assertions=[
                        {
                            "assertion": "unauthenticated_request_rejected",
                            "expected": True,
                            "observed": unauth.is_auth_denied,
                            "status": unauth.status_code,
                        }
                    ],
                )
            )

            if unauth.is_auth_denied:
                # A synthetic invalid-token probe is optional and clearly labelled.
                if metadata_bool(ctx, "allow_synthetic_auth_probe"):
                    return self._probe_synthetic_token(ctx, evidence)
                return passed(
                    ctx,
                    "unauthenticated request was rejected with 401/403",
                    evidence=evidence,
                )

            if unauth.is_success:
                severity = self._severity_for(unauth_signals)
                if baseline is not None and baseline.is_success:
                    if unauth_signals:
                        if auth_required:
                            return verified(
                                ctx,
                                "unauthenticated request returned data with sensitive markers "
                                "while an authenticated baseline also succeeded",
                                severity=severity,
                                impact=(
                                    "An unauthenticated caller may read data that the API "
                                    "appears to treat as protected."
                                ),
                                recommendation=(
                                    "Enforce authentication on this route and confirm the "
                                    "finding with a request from a clean, unauthenticated client."
                                ),
                                evidence=evidence,
                                assertions=[
                                    {
                                        "assertion": "unauthenticated_sensitive_data",
                                        "signals": unauth_signals[:20],
                                    }
                                ],
                            )
                        return potential(
                            ctx,
                            "unauthenticated request returned sensitive markers, but the "
                            "endpoint was not declared auth-required",
                            severity=severity,
                            impact=(
                                "The response contains sensitive markers, but configured "
                                "credentials alone do not establish that this route should "
                                "require authentication."
                            ),
                            recommendation=(
                                "Confirm the route's intended access policy. If it is "
                                "protected, declare it auth-required and enforce authentication."
                            ),
                            evidence=evidence,
                            reason="credentials_ref provides a baseline, not an access-policy expectation",
                        )
                    if (
                        response_fingerprint(unauth) == response_fingerprint(baseline)
                        and unauth.text.strip()
                    ):
                        return potential(
                            ctx,
                            "unauthenticated response is identical to the authenticated baseline",
                            severity=Severity.MEDIUM,
                            impact="The same response may be served to anonymous callers.",
                            recommendation=(
                                "Verify whether the route is intentionally public; if not, "
                                "enforce authentication and re-test."
                            ),
                            evidence=evidence,
                        )
                    return potential(
                        ctx,
                        "unauthenticated request succeeded but protected data could not be confirmed",
                        severity=Severity.MEDIUM,
                        impact="Anonymous access may be possible on a protected route.",
                        recommendation=(
                            "Compare anonymous and authenticated responses manually and "
                            "confirm whether the route should be public."
                        ),
                        evidence=evidence,
                    )

                if auth_required:
                    if unauth_signals:
                        return verified(
                            ctx,
                            "auth-required endpoint returned sensitive data without credentials",
                            severity=severity,
                            impact="Authentication may be missing on a declared protected route.",
                            recommendation=(
                                "Require authentication for this route and confirm with a "
                                "clean unauthenticated request."
                            ),
                            evidence=evidence,
                            assertions=[
                                {
                                    "assertion": "unauthenticated_sensitive_data",
                                    "signals": unauth_signals[:20],
                                }
                            ],
                        )
                    return potential(
                        ctx,
                        "auth-required endpoint returned a success status without credentials",
                        severity=Severity.MEDIUM,
                        impact="Anonymous callers may reach a route declared as protected.",
                        recommendation=(
                            "Confirm the route's intended access policy and enforce "
                            "authentication if it should not be public."
                        ),
                        evidence=evidence,
                    )

                return inconclusive(
                    ctx,
                    "unauthenticated request returned a success status but the endpoint "
                    "was not declared protected",
                    reason="public endpoints are not an authentication finding by themselves",
                    evidence=evidence,
                )

            if unauth.is_redirect:
                return inconclusive(
                    ctx,
                    "unauthenticated request returned a redirect; redirects are not followed",
                    reason=f"status {unauth.status_code}",
                    evidence=evidence,
                )
            if unauth.is_server_error:
                return inconclusive(
                    ctx,
                    "unauthenticated request caused a server error; no authentication "
                    "conclusion is drawn from a failed response",
                    reason=f"status {unauth.status_code}",
                    evidence=evidence,
                )
            return inconclusive(
                ctx,
                "unexpected unauthenticated response status",
                reason=f"status {unauth.status_code}",
                evidence=evidence,
            )
        except Exception as exc:  # controlled HTTP/safety failures
            return http_failure_outcome(ctx, exc)

    def _probe_synthetic_token(self, ctx, evidence: list) -> ModuleOutcome:
        token_name = first_metadata_string(ctx, "synthetic_token_name") or "sectest invalid"
        token = f"sectest-{uuid.uuid4().hex}"
        headers = ctx.synthetic_bearer_header(token)
        try:
            probe = ctx.get(headers=headers)
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence.append(
            ctx.evidence_for(
                probe,
                assertions=[
                    {
                        "assertion": "invalid_synthetic_token_rejected",
                        "expected": True,
                        "observed": probe.is_auth_denied,
                        "status": probe.status_code,
                        "token_label": token_name,
                    }
                ],
            )
        )

        if probe.is_auth_denied:
            return passed(
                ctx,
                "an invalid synthetic token was rejected with 401/403",
                evidence=evidence,
            )
        if probe.is_success:
            signals = body_sensitive_signals(probe)
            return potential(
                ctx,
                "a syntactically invalid synthetic token received a success status",
                severity=self._severity_for(signals),
                impact="Token validation may be incomplete for this route.",
                recommendation=(
                    "Confirm token validation behavior with the application owner and "
                    "re-test using a clearly invalid credential."
                ),
                evidence=evidence,
            )
        return inconclusive(
            ctx,
            "invalid synthetic token probe returned an inconclusive status",
            reason=f"status {probe.status_code}",
            evidence=evidence,
        )
