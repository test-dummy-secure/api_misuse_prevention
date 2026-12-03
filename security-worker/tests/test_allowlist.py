"""Unit tests for host allowlist and environment approval.

These tests were written but NOT executed in this workspace because Python and
the project dependencies are unavailable in the authoring environment.
"""

from __future__ import annotations

import unittest

from app.scope import (
    ScopeViolation,
    host_is_allowed,
    is_environment_approved,
    is_loopback_host,
    parse_allow_hosts,
    scope_violation_reason,
    url_parts,
)


class AllowlistTests(unittest.TestCase):
    def test_exact_host_is_allowed(self) -> None:
        self.assertTrue(host_is_allowed("https://api.example.com/v1", ["api.example.com"]))

    def test_case_insensitive_host_match(self) -> None:
        self.assertTrue(host_is_allowed("https://API.Example.COM/v1", ["api.example.com"]))

    def test_subdomain_is_not_allowed_implicitly(self) -> None:
        self.assertFalse(
            host_is_allowed("https://evil.example.com/v1", ["api.example.com"])
        )

    def test_trailing_dot_is_normalised(self) -> None:
        self.assertTrue(host_is_allowed("https://api.example.com./v1", ["api.example.com"]))

    def test_port_specific_entry_only_matches_that_port(self) -> None:
        self.assertTrue(
            host_is_allowed("https://api.example.com:8443/v1", ["api.example.com:8443"])
        )
        self.assertFalse(
            host_is_allowed("https://api.example.com:9443/v1", ["api.example.com:8443"])
        )

    def test_host_only_entry_matches_default_https_port(self) -> None:
        self.assertTrue(host_is_allowed("https://api.example.com/v1", ["api.example.com:443"]))

    def test_wildcard_entry_is_rejected(self) -> None:
        with self.assertRaises(ScopeViolation):
            parse_allow_hosts(["*.example.com"])

    def test_url_entry_is_rejected(self) -> None:
        with self.assertRaises(ScopeViolation):
            parse_allow_hosts(["https://api.example.com"])

    def test_empty_allowlist_is_rejected(self) -> None:
        with self.assertRaises(ScopeViolation):
            parse_allow_hosts([])

    def test_url_with_userinfo_is_rejected(self) -> None:
        with self.assertRaises(ScopeViolation):
            url_parts("https://user:pass@api.example.com/v1")

    def test_non_http_scheme_is_rejected(self) -> None:
        with self.assertRaises(ScopeViolation):
            url_parts("ftp://api.example.com/file")

    def test_ipv6_entry_with_port(self) -> None:
        parsed = parse_allow_hosts(["[::1]:8080"])
        self.assertEqual(parsed, [("::1", 8080)])
        self.assertTrue(host_is_allowed("http://[::1]:8080/health", ["[::1]:8080"]))

    def test_violation_reason_is_none_for_allowed_host(self) -> None:
        self.assertIsNone(
            scope_violation_reason("https://api.example.com/v1", ["api.example.com"])
        )

    def test_violation_reason_mentions_unlisted_host(self) -> None:
        reason = scope_violation_reason(
            "https://other.example.com/v1", ["api.example.com"]
        )
        self.assertIsNotNone(reason)
        self.assertIn("not in scope", reason or "")

    def test_environment_approval(self) -> None:
        self.assertTrue(is_environment_approved("Production", ["production"]))
        self.assertFalse(is_environment_approved("staging", ["production"]))
        self.assertFalse(is_environment_approved(None, ["production"]))

    def test_loopback_detection(self) -> None:
        self.assertTrue(is_loopback_host("localhost"))
        self.assertTrue(is_loopback_host("127.0.0.1"))
        self.assertTrue(is_loopback_host("::1"))
        self.assertFalse(is_loopback_host("api.example.com"))


if __name__ == "__main__":
    unittest.main()
