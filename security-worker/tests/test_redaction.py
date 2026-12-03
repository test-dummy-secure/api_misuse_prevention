"""Unit tests for evidence redaction.

These tests were written but NOT executed in this workspace because Python and
the project dependencies are unavailable in the authoring environment.
"""

from __future__ import annotations

import unittest

from app.redaction import (
    REDACTED,
    REDACTED_CARD,
    REDACTED_EMAIL,
    REDACTED_SECRET,
    REDACTED_SSN,
    REDACTED_TOKEN,
    Redactor,
    is_sensitive_key,
    pii_kinds,
)


class RedactorTests(unittest.TestCase):
    def test_sensitive_headers_are_redacted(self) -> None:
        redacted = Redactor().redact_headers(
            {
                "Authorization": "Bearer abcdef1234567890",
                "Cookie": "session=supersecret",
                "Content-Type": "application/json",
            }
        )
        self.assertEqual(redacted["authorization"], REDACTED)
        self.assertEqual(redacted["cookie"], REDACTED)
        self.assertEqual(redacted["content-type"], "application/json")

    def test_nested_sensitive_keys_are_redacted(self) -> None:
        redacted = Redactor().redact_json(
            {
                "user": {
                    "email": "person@example.com",
                    "profile": {"password": "hunter2", "display_name": "A"},
                },
                "items": [{"api_key": "value", "count": 2}],
            }
        )
        self.assertEqual(redacted["user"]["email"], REDACTED)
        self.assertEqual(redacted["user"]["profile"]["password"], REDACTED)
        self.assertEqual(redacted["items"][0]["api_key"], REDACTED)
        self.assertEqual(redacted["items"][0]["count"], 2)

    def test_pii_patterns_are_redacted(self) -> None:
        text = "mail person@example.com ssn 123-45-6789 card 4111 1111 1111 1111"
        redacted = Redactor().redact_text(text)
        self.assertIn(REDACTED_EMAIL, redacted)
        self.assertIn(REDACTED_SSN, redacted)
        self.assertIn(REDACTED_CARD, redacted)
        self.assertNotIn("person@example.com", redacted)
        self.assertNotIn("123-45-6789", redacted)

    def test_bearer_and_jwt_are_redacted(self) -> None:
        jwt = (
            "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9"
            ".eyJzdWIiOiIxMjM0NTY3ODkwIn0"
            ".signaturepart1234567890"
        )
        redacted = Redactor().redact_text(f"Authorization: Bearer {jwt}")
        self.assertNotIn(jwt, redacted)
        self.assertIn(REDACTED, redacted)

    def test_private_key_is_redacted(self) -> None:
        key = (
            "-----BEGIN PRIVATE KEY-----\n"
            "MIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n"
            "-----END PRIVATE KEY-----"
        )
        redacted = Redactor().redact_text(key)
        self.assertNotIn("MIIEvQIBADANBgkqhkiG9w0BAQEFAASC", redacted)
        self.assertIn("[REDACTED_PRIVATE_KEY]", redacted)

    def test_url_query_secret_is_redacted(self) -> None:
        url = "https://api.example.com/items?token=secretvalue&page=2"
        redacted = Redactor().redact_url(url)
        self.assertNotIn("secretvalue", redacted)
        self.assertIn("page=2", redacted)

    def test_registered_secret_literal_is_redacted(self) -> None:
        redactor = Redactor()
        redactor.add_secret("s3cr3t-value-from-env")
        redacted = redactor.redact_text("value=s3cr3t-value-from-env")
        self.assertIn(REDACTED_SECRET, redacted)
        self.assertNotIn("s3cr3t-value-from-env", redacted)

    def test_non_sensitive_text_is_preserved(self) -> None:
        redactor = Redactor()
        text = "status=200 content_type=application/json"
        self.assertEqual(redactor.redact_text(text), text)

    def test_sensitive_key_detection(self) -> None:
        self.assertTrue(is_sensitive_key("Authorization"))
        self.assertTrue(is_sensitive_key("refresh_token"))
        self.assertTrue(is_sensitive_key("user_email"))
        self.assertFalse(is_sensitive_key("content-type"))

    def test_pii_kinds_does_not_return_values(self) -> None:
        kinds = pii_kinds("contact person@example.com card 4111 1111 1111 1111")
        self.assertIn("email", kinds)
        self.assertIn("payment_card", kinds)
        self.assertNotIn("person@example.com", kinds)

    def test_long_token_is_redacted(self) -> None:
        token = "a" * 48
        redacted = Redactor().redact_text(f"value {token} end")
        self.assertNotIn(token, redacted)
        self.assertIn(REDACTED_TOKEN, redacted)


if __name__ == "__main__":
    unittest.main()
