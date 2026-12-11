from __future__ import annotations

import unittest

from app.config import Settings
from app.models import Job
from app.modules import BolaIdorModule, select_module
from app.runner import Runner


class RunnerContractTests(unittest.TestCase):
    def test_seeded_test_key_selects_its_module(self) -> None:
        job = Job.model_validate({
            "assessment_run_id": 1,
            "assessment_result_id": 2,
            "api": {"url": "http://127.0.0.1:9080/health"},
            "test": {"key": "BOLA_OBJECT_ACCESS", "category": "authorization"},
            "scope": {"allow_hosts": ["127.0.0.1"]},
        })

        self.assertIsInstance(select_module(job), BolaIdorModule)

    def test_result_keeps_assessment_api_item_identifier(self) -> None:
        job = {
            "assessment_run_id": 1,
            "assessment_result_id": 2,
            "assessment_api_item_id": 3,
            "api": {
                "url": "http://127.0.0.1:9080/health",
                "method": "GET",
            },
            "test": {"key": "TEST", "category": "configuration"},
            "scope": {
                "allow_hosts": ["127.0.0.1"],
                "approved_environments": ["local"],
            },
            "environment": "local",
            "approval": {"approved": False},
        }

        result = Runner(Settings()).process_payload(job)

        self.assertIsNotNone(result)
        self.assertIsInstance(result, list)
        self.assertEqual(result[0].assessment_api_item_id, 3)
        self.assertEqual(result[0].status.value, "Blocked")


if __name__ == "__main__":
    unittest.main()
