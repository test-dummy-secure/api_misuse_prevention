"""Function-level authorization checks with explicit role expectations."""

from __future__ import annotations

from ..models import Severity
from ._common import (
    body_sensitive_signals,
    first_metadata_string,
    http_failure_outcome,
    inconclusive,
    metadata_bool,
    not_applicable,
    passed,
    potential,
    response_fingerprint,
    verified,
)
from .base import ModuleOutcome, SecurityModule


class AuthorizationModule(SecurityModule):
    key = "authorization"
    category = "Authorization"
    owasp = "API5:2023 Broken Function Level Authorization"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_authorization", "skip_bfla"):
            return False, "authorization checks disabled by job metadata"
        if not ctx.primary_credential_available:
            return False, "authorization checks require a primary credential (selected in assessment)"
        if not self._has_forbidden(ctx):
            return False, (
                "no forbidden/low-privilege credential supplied; role expectations must be "
                "explicit rather than inferred"
            )
        return True, ""

    @staticmethod
    def _forbidden_ref(ctx) -> str | None:
        return first_metadata_string(
            ctx,
            "forbidden_credentials_ref",
            "forbidden_credential_ref",
            "unauthorized_credentials_ref",
            "denied_credentials_ref",
        )

    @staticmethod
    def _has_forbidden(ctx) -> bool:
        if bool(getattr(ctx.job.api, "forbidden_headers", None)):
            return True
        return bool(AuthorizationModule._forbidden_ref(ctx))

    @staticmethod
    def _severity_for(signals: list[str]) -> Severity:
        if signals:
            return Severity.HIGH
        return Severity.MEDIUM

    def run(self, ctx) -> ModuleOutcome:
        forbidden_ref = self._forbidden_ref(ctx)
        has_forbidden_headers = bool(getattr(ctx.job.api, "forbidden_headers", None))
        if not forbidden_ref and not has_forbidden_headers:
            return not_applicable(ctx, "no explicit forbidden (low-privilege) credential was supplied")

        role_label = first_metadata_string(ctx, "required_role", "expected_role", "role")
        evidence = []

        try:
            baseline = ctx.get(use_primary=True)
            evidence.append(
                ctx.evidence_for(
                    baseline,
                    assertions=[
                        {
                            "assertion": "primary_credential_baseline_succeeded",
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
                    "primary credential baseline did not succeed; authorization cannot be judged",
                    reason=f"baseline status {baseline.status_code}",
                    evidence=evidence,
                )

            if forbidden_ref:
                probe = ctx.get(credential_ref=forbidden_ref)
            else:
                probe = ctx.get(use_forbidden=True)
            signals = body_sensitive_signals(probe)
            evidence.append(
                ctx.evidence_for(
                    probe,
                    assertions=[
                        {
                            "assertion": "forbidden_credential_denied",
                            "expected": True,
                            "observed": probe.is_auth_denied,
                            "status": probe.status_code,
                            "role": role_label,
                        }
                    ],
                )
            )

            if probe.is_auth_denied:
                return passed(
                    ctx,
                    "the credential declared forbidden was denied with 401/403",
                    evidence=evidence,
                )

            if probe.is_success:
                if signals:
                    return verified(
                        ctx,
                        "a credential declared forbidden accessed a protected response "
                        "containing sensitive markers",
                        severity=self._severity_for(signals),
                        impact=(
                            "A lower-privileged or explicitly forbidden principal may "
                            "invoke this function."
                        ),
                        recommendation=(
                            "Enforce function-level authorization for this route and "
                            "confirm with the same principal in a controlled re-test."
                        ),
                        evidence=evidence,
                        assertions=[
                            {
                                "assertion": "forbidden_credential_sensitive_data",
                                "signals": signals[:20],
                                "role": role_label,
                            }
                        ],
                    )

                if (
                    response_fingerprint(probe) == response_fingerprint(baseline)
                    and probe.text.strip()
                ):
                    return potential(
                        ctx,
                        "a credential declared forbidden received the same response as the "
                        "authorized baseline",
                        severity=Severity.MEDIUM,
                        impact="Function-level authorization may be missing or too broad.",
                        recommendation=(
                            "Verify the role model manually and restrict this route to the "
                            "roles that actually require it."
                        ),
                        evidence=evidence,
                        reason="response comparison alone cannot prove role ownership",
                    )

                return potential(
                    ctx,
                    "a credential declared forbidden received a success status",
                    severity=Severity.MEDIUM,
                    impact="The endpoint may be callable by principals that should be denied.",
                    recommendation=(
                        "Confirm the intended role policy with the application owner and "
                        "enforce function-level authorization."
                    ),
                    evidence=evidence,
                )

            if probe.is_redirect:
                return inconclusive(
                    ctx,
                    "forbidden-credential probe returned a redirect; redirects are not followed",
                    reason=f"status {probe.status_code}",
                    evidence=evidence,
                )
            return inconclusive(
                ctx,
                "forbidden-credential probe returned an inconclusive status",
                reason=f"status {probe.status_code}",
                evidence=evidence,
            )
        except Exception as exc:
            return http_failure_outcome(ctx, exc)
