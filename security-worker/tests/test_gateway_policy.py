"""Unit tests for the metadata-only gateway policy audit module.

The module must never send target traffic and must report conservative,
explainable configuration weaknesses from route metadata only.
"""

from __future__ import annotations

import unittest

from app.models import FindingClassification, Severity, Status
from app.modules.gateway_policy import GatewayPolicyAuditModule
from app.redaction import Redactor


class FakeContext:
    def __init__(self, metadata: dict) -> None:
        self.metadata = metadata
        self.redactor = Redactor()


def run(metadata: dict):
    module = GatewayPolicyAuditModule()
    ctx = FakeContext(metadata)
    applies, reason = module.applies(ctx)
    if not applies:
        return applies, reason, None
    return applies, reason, module.run(ctx)


class GatewayPolicyAuditTests(unittest.TestCase):
    def test_module_is_metadata_only(self) -> None:
        self.assertTrue(GatewayPolicyAuditModule().metadata_only)

    def test_external_route_without_auth_is_a_medium_finding(self) -> None:
        applies, _, outcome = run(
            {
                "gateway_exposure": "external",
                "gateway_methods": ["GET"],
                "gateway_plugins": {"proxy-rewrite": {}},
            }
        )

        self.assertTrue(applies)
        self.assertEqual(outcome.status, Status.FAILED)
        self.assertEqual(outcome.classification, FindingClassification.CONFIGURATION)
        self.assertEqual(outcome.severity, Severity.MEDIUM)
        self.assertIn("authentication", outcome.summary)

    def test_auth_and_rate_limit_route_passes(self) -> None:
        applies, _, outcome = run(
            {
                "gateway_exposure": "external",
                "gateway_methods": ["GET"],
                "gateway_plugins": {
                    "key-auth": {"hide_credentials": True},
                    "limit-count": {"count": 100},
                },
            }
        )

        self.assertTrue(applies)
        self.assertEqual(outcome.status, Status.PASSED)
        self.assertEqual(outcome.classification, FindingClassification.INFORMATIONAL)

    def test_credentials_not_hidden_is_reported(self) -> None:
        applies, _, outcome = run(
            {
                "gateway_exposure": "internal",
                "gateway_methods": ["GET"],
                "gateway_plugins": {
                    "key-auth": {"hide_credentials": False},
                    "limit-req": {"rate": 5},
                },
            }
        )

        self.assertTrue(applies)
        self.assertEqual(outcome.severity, Severity.LOW)
        self.assertIn("credentials_not_hidden", outcome.summary)

    def test_wildcard_cors_with_credentials_is_medium(self) -> None:
        applies, _, outcome = run(
            {
                "gateway_exposure": "internal",
                "gateway_methods": ["GET"],
                "gateway_plugins": {
                    "key-auth": {"hide_credentials": True},
                    "limit-req": {"rate": 5},
                    "cors": {"allow_origins": "*", "allow_credential": True},
                },
            }
        )

        self.assertTrue(applies)
        self.assertEqual(outcome.severity, Severity.MEDIUM)
        self.assertIn("cors", outcome.summary)

    def test_serverless_plugin_is_high(self) -> None:
        applies, _, outcome = run(
            {
                "gateway_exposure": "internal",
                "gateway_methods": ["GET"],
                "gateway_plugins": {
                    "key-auth": {"hide_credentials": True},
                    "limit-req": {"rate": 5},
                    "serverless-pre-function": {"functions": ["return true"]},
                },
            }
        )

        self.assertTrue(applies)
        self.assertEqual(outcome.severity, Severity.HIGH)
        self.assertIn("serverless-pre-function", outcome.summary)

    def test_non_apisix_gateway_is_not_applicable(self) -> None:
        module = GatewayPolicyAuditModule()
        applies, reason = module.applies(
            FakeContext({"gateway_type": "aws_api_gateway", "gateway_plugins": {}})
        )
        self.assertFalse(applies)
        self.assertIn("aws_api_gateway", reason)

    def test_missing_plugin_metadata_is_not_applicable(self) -> None:
        module = GatewayPolicyAuditModule()
        applies, reason = module.applies(FakeContext({}))
        self.assertFalse(applies)
        self.assertIn("plugin metadata", reason)


if __name__ == "__main__":
    unittest.main()
