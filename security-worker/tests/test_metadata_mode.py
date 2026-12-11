"""Safety tests for metadata-only assessment mode.

Metadata mode is used by the passive assessment mode. It must skip network
scope checks because it sends no traffic, while every traffic-sending job must
still pass the full allowlist/approval policy.
"""

from __future__ import annotations

import unittest

from app.config import Settings
from app.models import Job
from app.modules import GatewayPolicyAuditModule, select_module
from app.runner import Runner
from app.safety import validate_job_safety


def job(**overrides) -> Job:
    payload = {
        "assessment_run_id": 1,
        "assessment_result_id": 2,
        "api": {
            "url": "http://127.0.0.1:9080/health",
            "method": "GET",
        },
        "test": {"key": "GATEWAY_POLICY_AUDIT", "category": "gateway_configuration"},
        "scope": {"allow_hosts": ["127.0.0.1"]},
        "mode": "metadata",
    }
    payload.update(overrides)
    return Job.model_validate(payload)


class MetadataModeSafetyTests(unittest.TestCase):
    def test_metadata_mode_skips_network_scope_and_approval_checks(self) -> None:
        reasons = validate_job_safety(job())

        self.assertEqual(reasons, [])

    def test_metadata_mode_still_rejects_raw_secrets(self) -> None:
        unsafe = job(api={
            "url": "http://127.0.0.1:9080/health",
            "method": "GET",
            "auth_context": "Bearer abc123",
        })

        reasons = validate_job_safety(unsafe)
        self.assertTrue(any("raw credential" in reason for reason in reasons))

    def test_active_mode_still_requires_approval_and_scope(self) -> None:
        active = job(mode="active-authorized", api={
            "url": "http://127.0.0.1:9080/health",
            "method": "POST",
        })

        reasons = validate_job_safety(active)
        joined = "; ".join(reasons)
        self.assertIn("explicit approval", joined)
        self.assertIn("environment", joined)
        self.assertIn("plain HTTP", joined)
        self.assertIn("may change state", joined)

    def test_gateway_audit_key_selects_metadata_module(self) -> None:
        self.assertIsInstance(select_module(job()), GatewayPolicyAuditModule)

    def test_runner_rejects_traffic_module_in_metadata_mode(self) -> None:
        traffic_job = job(
            test={"key": "BOLA_OBJECT_ACCESS", "category": "authorization"},
            api={
                "url": "http://127.0.0.1:9080/health",
                "method": "GET",
            },
        )

        result = Runner(Settings()).run_job(traffic_job)

        self.assertEqual(result.status.value, "Blocked")
        self.assertIn("metadata", result.summary)
        self.assertEqual(result.requests_sent, 0)

    def test_runner_runs_gateway_audit_without_target_traffic(self) -> None:
        audit_job = job(api={
            "url": "http://127.0.0.1:9080/health",
            "method": "GET",
            "metadata": {
                "gateway_type": "apisix",
                "gateway_exposure": "external",
                "gateway_methods": ["GET"],
                "gateway_plugins": {"key-auth": {"hide_credentials": True}, "limit-req": {}},
            },
        })

        result = Runner(Settings()).run_job(audit_job)

        self.assertEqual(result.status.value, "Passed")
        self.assertEqual(result.requests_sent, 0)


if __name__ == "__main__":
    unittest.main()
