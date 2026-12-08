"""BOLA / IDOR checks using two independent credentials.

Object ownership cannot be proven from HTTP responses alone. This module
therefore reports at most a Potential Vulnerability and documents the manual
verification step needed for confirmation.
"""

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
)
from .base import ModuleOutcome, SecurityModule


class BolaIdorModule(SecurityModule):
    key = "bola_idor"
    category = "Broken Object Level Authorization"
    owasp = "API1:2023 Broken Object Level Authorization"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_bola", "skip_idor"):
            return False, "BOLA/IDOR checks disabled by job metadata"
        if not ctx.primary_credential_available:
            return False, "BOLA/IDOR checks require a primary credential (selected in assessment)"
        if not self._has_secondary(ctx):
            return False, "a second (non-owner) credential is required"
        if not metadata_bool(
            ctx,
            "bola_expect_denied",
            "bola_object_owned_by_primary",
            "object_owned_by_primary",
        ):
            return False, (
                "an explicit ownership expectation is required; the worker will not "
                "guess which principal owns an object"
            )
        if not first_metadata_string(ctx, "object_id", "bola_object_id", "object_marker"):
            return False, "no object marker/id was supplied for the ownership check"
        return True, ""

    @staticmethod
    def _secondary_ref(ctx) -> str | None:
        return first_metadata_string(
            ctx,
            "bola_secondary_credentials_ref",
            "secondary_credentials_ref",
            "comparison_credentials_ref",
            "other_user_credentials_ref",
        )

    @staticmethod
    def _has_secondary(ctx) -> bool:
        if bool(getattr(ctx.job.api, "secondary_headers", None)):
            return True
        return bool(BolaIdorModule._secondary_ref(ctx))

    def run(self, ctx) -> ModuleOutcome:
        secondary_ref = self._secondary_ref(ctx)
        has_secondary_headers = bool(getattr(ctx.job.api, "secondary_headers", None))
        if not secondary_ref and not has_secondary_headers:
            return not_applicable(ctx, "no secondary (non-owner) credential was supplied")

        object_id = first_metadata_string(
            ctx, "object_id", "bola_object_id", "object_marker"
        )
        evidence = []

        try:
            baseline = ctx.get(use_primary=True)
            evidence.append(
                ctx.evidence_for(
                    baseline,
                    assertions=[
                        {
                            "assertion": "owner_baseline_succeeded",
                            "expected": True,
                            "observed": baseline.is_success,
                            "status": baseline.status_code,
                            "object_marker": object_id,
                        }
                    ],
                )
            )
            if not baseline.is_success:
                return inconclusive(
                    ctx,
                    "owner baseline did not succeed; BOLA/IDOR cannot be judged",
                    reason=f"baseline status {baseline.status_code}",
                    evidence=evidence,
                )

            if secondary_ref:
                probe = ctx.get(credential_ref=secondary_ref)
            else:
                # Use injected secondary headers (no primary auth headers).
                probe = ctx.get(use_secondary=True)
            signals = body_sensitive_signals(probe)
            evidence.append(
                ctx.evidence_for(
                    probe,
                    assertions=[
                        {
                            "assertion": "non_owner_access_denied",
                            "expected": True,
                            "observed": probe.is_auth_denied,
                            "status": probe.status_code,
                            "object_marker": object_id,
                        }
                    ],
                )
            )

            if probe.is_auth_denied:
                return passed(
                    ctx,
                    "the non-owner credential was denied with 401/403",
                    evidence=evidence,
                )

            if probe.is_success:
                identical = (
                    response_fingerprint(probe) == response_fingerprint(baseline)
                    and bool(probe.text.strip())
                )
                if identical:
                    severity = Severity.HIGH if signals else Severity.MEDIUM
                    return potential(
                        ctx,
                        "the non-owner credential received the same response as the owner",
                        severity=severity,
                        impact=(
                            "A different principal may be able to read the same object by "
                            "changing its identifier."
                        ),
                        recommendation=(
                            "Verify object ownership server-side for every request. "
                            "Confirm this finding manually with two test accounts."
                        ),
                        evidence=evidence,
                        reason=(
                            "identical responses are strong evidence but object ownership "
                            "must still be confirmed manually"
                        ),
                    )
                return potential(
                    ctx,
                    "the non-owner credential received a success status",
                    severity=Severity.MEDIUM,
                    impact="A different principal may be able to reach another user's object.",
                    recommendation=(
                        "Enforce per-object authorization and confirm the finding with a "
                        "controlled two-account re-test."
                    ),
                    evidence=evidence,
                )

            if probe.is_redirect:
                return inconclusive(
                    ctx,
                    "non-owner probe returned a redirect; redirects are not followed",
                    reason=f"status {probe.status_code}",
                    evidence=evidence,
                )
            return inconclusive(
                ctx,
                "non-owner probe returned an inconclusive status",
                reason=f"status {probe.status_code}",
                evidence=evidence,
            )
        except Exception as exc:
            return http_failure_outcome(ctx, exc)
