from __future__ import annotations

import unittest
from typing import Any

from app.http import HttpObservation
from app.models import Evidence, FindingClassification, Severity, Status
from app.modules.authentication import AuthenticationModule
from app.redaction import Redactor


def observation(status_code: int, body: str = "") -> HttpObservation:
    return HttpObservation(
        method="GET",
        url="http://127.0.0.1:9080/test",
        status_code=status_code,
        headers={"content-type": "application/json"},
        text=body,
        request_redacted={"method": "GET"},
        response_redacted={"status": status_code},
    )


class FakeContext:
    def __init__(
        self,
        responses: list[HttpObservation],
        *,
        metadata: dict[str, Any] | None = None,
        primary_credential_available: bool = True,
    ) -> None:
        self.responses = list(responses)
        self.metadata = metadata or {}
        self.primary_credential_available = primary_credential_available
        self.requests: list[dict[str, Any]] = []
        self.redactor = Redactor()

    def get(self, **kwargs: Any) -> HttpObservation:
        self.requests.append(kwargs)
        return self.responses.pop(0)

    def evidence_for(
        self,
        response: HttpObservation,
        *,
        assertions: list[dict[str, Any]] | None = None,
    ) -> Evidence:
        return Evidence(
            type="http_exchange",
            request_redacted=response.request_redacted,
            response_redacted=response.response_redacted,
            assertions=assertions or [],
        )

    @staticmethod
    def synthetic_bearer_header(token: str) -> dict[str, str]:
        return {"Authorization": f"Bearer {token}"}


class AuthenticationModuleTests(unittest.TestCase):
    def setUp(self) -> None:
        self.module = AuthenticationModule()

    def test_public_route_without_credentials_is_not_applicable(self) -> None:
        ctx = FakeContext([], primary_credential_available=False)

        applicable, reason = self.module.applies(ctx)

        self.assertFalse(applicable)
        self.assertIn("cannot distinguish", reason)

    def test_auth_required_route_needs_credentials_or_opted_in_probe(self) -> None:
        ctx = FakeContext(
            [],
            metadata={"auth_required": True},
            primary_credential_available=False,
        )

        applicable, _ = self.module.applies(ctx)
        self.assertFalse(applicable)

        ctx.metadata["allow_synthetic_auth_probe"] = True
        applicable, _ = self.module.applies(ctx)
        self.assertTrue(applicable)

    def test_skip_metadata_disables_authentication_checks(self) -> None:
        ctx = FakeContext(
            [],
            metadata={"skip_authentication": True, "auth_required": True},
        )

        applicable, _ = self.module.applies(ctx)

        self.assertFalse(applicable)

    def test_sensitive_anonymous_response_needs_explicit_protected_expectation(self) -> None:
        ctx = FakeContext(
            [
                observation(200, '{"email":"person@example.test"}'),
                observation(200, '{"email":"person@example.test"}'),
            ]
        )

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.FAILED)
        self.assertEqual(outcome.classification, FindingClassification.POTENTIAL)
        self.assertEqual(len(outcome.evidence), 2)

    def test_declared_protected_route_with_sensitive_anonymous_data_is_verified(self) -> None:
        ctx = FakeContext(
            [
                observation(200, '{"email":"person@example.test"}'),
                observation(200, '{"email":"person@example.test"}'),
            ],
            metadata={"auth_required": True},
        )

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.FAILED)
        self.assertEqual(outcome.classification, FindingClassification.VERIFIED)
        self.assertEqual(outcome.severity, Severity.HIGH)

    def test_failed_authenticated_baseline_stops_before_anonymous_request(self) -> None:
        ctx = FakeContext([observation(401)])

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.INCONCLUSIVE)
        self.assertEqual(len(ctx.requests), 1)

    def test_unauthenticated_401_passes_without_synthetic_probe(self) -> None:
        ctx = FakeContext([observation(200), observation(401)])

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.PASSED)
        self.assertEqual(len(ctx.requests), 2)

    def test_synthetic_invalid_token_probe_is_opt_in(self) -> None:
        ctx = FakeContext(
            [observation(200), observation(401), observation(403)],
            metadata={"allow_synthetic_auth_probe": True},
        )

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.PASSED)
        self.assertEqual(len(ctx.requests), 3)
        self.assertTrue(
            ctx.requests[-1]["headers"]["Authorization"].startswith("Bearer sectest-")
        )

    def test_anonymous_redirect_is_inconclusive(self) -> None:
        ctx = FakeContext([observation(200), observation(302)])

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.INCONCLUSIVE)

    def test_anonymous_server_error_is_inconclusive(self) -> None:
        ctx = FakeContext([observation(200), observation(500)])

        outcome = self.module.run(ctx)

        self.assertEqual(outcome.status, Status.INCONCLUSIVE)


if __name__ == "__main__":
    unittest.main()
