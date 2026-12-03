"""Benign input-reflection probes.

Only a harmless marker is appended as a query parameter. The module never
sends destructive payloads, does not attempt SQL injection exploitation, and
never marks a finding Verified from reflection alone.
"""

from __future__ import annotations

import uuid

from ..models import Severity
from ._common import (
    first_metadata_string,
    has_sql_error_signature,
    has_stack_trace_signature,
    http_failure_outcome,
    inconclusive,
    metadata_bool,
    passed,
    potential,
)
from .base import ModuleOutcome, SecurityModule


class InputValidationModule(SecurityModule):
    key = "input_validation"
    category = "Input Validation"
    owasp = "API3:2023 Broken Object Property Level Authorization"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_input_validation"):
            return False, "input validation checks disabled by job metadata"
        if ctx.api.method.upper() != "GET":
            return False, "benign reflection probes are only run against GET endpoints"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        parameter = (
            first_metadata_string(ctx, "input_probe_param", "probe_parameter")
            or "sectest_probe"
        )
        token = f"sectest-{uuid.uuid4().hex}"
        marker = f"{token}'\"><"

        try:
            observation = ctx.get(params={parameter: marker})
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence = [
            ctx.evidence_for(
                observation,
                assertions=[
                    {
                        "assertion": "benign_marker_not_reflected",
                        "expected": True,
                        "observed": token not in observation.text,
                        "status": observation.status_code,
                        "parameter": parameter,
                    }
                ],
            )
        ]

        if has_sql_error_signature(observation.text):
            return potential(
                ctx,
                "a benign marker produced a database error signature",
                severity=Severity.HIGH,
                impact="Input may reach a database layer without safe parameterization.",
                recommendation=(
                    "Review parameterized query usage for this endpoint and confirm "
                    "manually with the application owner."
                ),
                evidence=evidence,
                reason="error signature is a signal, not exploitation evidence",
            )

        if has_stack_trace_signature(observation.text):
            return potential(
                ctx,
                "a benign marker produced a verbose stack trace or debug output",
                severity=Severity.MEDIUM,
                impact="Internal implementation details may be exposed to callers.",
                recommendation="Disable debug output in the deployed environment.",
                evidence=evidence,
            )

        if observation.status_code in {400, 422}:
            return passed(
                ctx,
                "the endpoint rejected the benign marker with a client error",
                evidence=evidence,
            )

        if token and token in observation.text:
            return potential(
                ctx,
                "the benign marker was reflected in the response",
                severity=Severity.MEDIUM,
                impact=(
                    "Reflected input can enable cross-site scripting or response "
                    "splitting if it is rendered unsafely."
                ),
                recommendation=(
                    "Encode output contextually and validate query parameters. Confirm "
                    "rendering behavior manually."
                ),
                evidence=evidence,
                reason="reflection alone does not prove script execution",
            )

        if observation.is_success or observation.is_redirect:
            return passed(
                ctx,
                "the benign marker was accepted without a reflection or error signature",
                evidence=evidence,
            )

        if observation.is_server_error:
            return inconclusive(
                ctx,
                "the benign marker caused a server error; failed HTTP alone is not a finding",
                reason=f"status {observation.status_code}",
                evidence=evidence,
            )

        return inconclusive(
            ctx,
            "unexpected response to the benign marker",
            reason=f"status {observation.status_code}",
            evidence=evidence,
        )
