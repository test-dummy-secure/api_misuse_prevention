"""Conservative HTTP security-configuration observations."""

from __future__ import annotations

from urllib.parse import urlsplit

from ..models import Severity
from ._common import (
    configuration_finding,
    header_present,
    header_value,
    http_failure_outcome,
    inconclusive,
    metadata_bool,
    passed,
)
from .base import ModuleOutcome, SecurityModule


def _cookie_flags(cookie_header: str) -> tuple[str, dict[str, str]]:
    parts = [part.strip() for part in cookie_header.split(";") if part.strip()]
    if not parts:
        return "", {}
    name = parts[0].split("=", 1)[0].strip() or "(unnamed)"
    attributes: dict[str, str] = {}
    for part in parts[1:]:
        if "=" in part:
            key, value = part.split("=", 1)
            attributes[key.strip().lower()] = value.strip()
        else:
            attributes[part.strip().lower()] = ""
    return name, attributes


class SecurityConfigurationModule(SecurityModule):
    key = "security_configuration"
    category = "Security Configuration"
    owasp = "API8:2023 Security Misconfiguration"

    def applies(self, ctx) -> tuple[bool, str]:
        if metadata_bool(ctx, "skip_security_configuration", "skip_headers"):
            return False, "security configuration checks disabled by job metadata"
        if ctx.api.method.upper() not in {"GET", "HEAD"}:
            return False, "configuration checks only run against read-only methods"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        try:
            observation = ctx.get()
        except Exception as exc:
            return http_failure_outcome(ctx, exc)

        evidence = [ctx.evidence_for(observation)]

        if not observation.is_success:
            return inconclusive(
                ctx,
                "configuration headers could not be assessed from a failed response",
                reason=f"status {observation.status_code}",
                evidence=evidence,
            )

        scheme = urlsplit(ctx.api.url).scheme.lower()
        is_html = "text/html" in observation.content_type
        weaknesses: list[dict[str, object]] = []
        observations: list[str] = []

        if scheme == "https" and not header_present(
            observation, "strict-transport-security"
        ):
            weaknesses.append(
                {
                    "header": "Strict-Transport-Security",
                    "severity": Severity.LOW,
                    "detail": "HSTS is not advertised on an HTTPS response.",
                    "recommendation": "Send an appropriate HSTS max-age policy.",
                }
            )

        if not header_present(observation, "x-content-type-options"):
            weaknesses.append(
                {
                    "header": "X-Content-Type-Options",
                    "severity": Severity.LOW,
                    "detail": "MIME sniffing protection is not advertised.",
                    "recommendation": "Send X-Content-Type-Options: nosniff.",
                }
            )

        if is_html and not header_present(observation, "content-security-policy"):
            weaknesses.append(
                {
                    "header": "Content-Security-Policy",
                    "severity": Severity.LOW,
                    "detail": "HTML response has no Content-Security-Policy.",
                    "recommendation": "Define a restrictive CSP for rendered HTML.",
                }
            )

        if is_html and not header_present(observation, "x-frame-options") and not (
            "frame-ancestors" in header_value(observation, "content-security-policy").lower()
        ):
            weaknesses.append(
                {
                    "header": "X-Frame-Options",
                    "severity": Severity.LOW,
                    "detail": "HTML response has no framing protection.",
                    "recommendation": "Send X-Frame-Options or a CSP frame-ancestors rule.",
                }
            )

        allow_origin = header_value(observation, "access-control-allow-origin").strip()
        allow_credentials = (
            header_value(observation, "access-control-allow-credentials")
            .strip()
            .lower()
            == "true"
        )
        if allow_origin == "*" and allow_credentials:
            weaknesses.append(
                {
                    "header": "Access-Control-Allow-Origin",
                    "severity": Severity.MEDIUM,
                    "detail": "Wildcard CORS origin is combined with credentials.",
                    "recommendation": "Use an explicit origin allowlist for credentialed CORS.",
                }
            )
        elif allow_origin == "*":
            weaknesses.append(
                {
                    "header": "Access-Control-Allow-Origin",
                    "severity": Severity.LOW,
                    "detail": "CORS allows any origin.",
                    "recommendation": "Restrict CORS to known client origins where possible.",
                }
            )

        for header in observation.set_cookie_headers:
            name, attributes = _cookie_flags(header)
            if "secure" not in attributes:
                weaknesses.append(
                    {
                        "header": "Set-Cookie",
                        "severity": Severity.LOW,
                        "detail": f"Cookie {name!r} is missing the Secure attribute.",
                        "recommendation": "Mark session cookies Secure.",
                    }
                )
            if "httponly" not in attributes:
                weaknesses.append(
                    {
                        "header": "Set-Cookie",
                        "severity": Severity.LOW,
                        "detail": f"Cookie {name!r} is missing the HttpOnly attribute.",
                        "recommendation": "Mark session cookies HttpOnly.",
                    }
                )
            if attributes.get("samesite", "").lower() == "none" and "secure" not in attributes:
                weaknesses.append(
                    {
                        "header": "Set-Cookie",
                        "severity": Severity.MEDIUM,
                        "detail": f"Cookie {name!r} uses SameSite=None without Secure.",
                        "recommendation": "Send SameSite=None cookies only over HTTPS with Secure.",
                    }
                )

        for header in ("referrer-policy", "permissions-policy"):
            if not header_present(observation, header):
                observations.append(f"missing optional {header} header")
        for header in ("server", "x-powered-by"):
            if header_present(observation, header):
                observations.append(f"{header} header advertises implementation details")

        if weaknesses:
            severity = max(
                (item["severity"] for item in weaknesses),
                key=lambda value: {
                    Severity.INFORMATIONAL: 0,
                    Severity.LOW: 1,
                    Severity.MEDIUM: 2,
                    Severity.HIGH: 3,
                    Severity.CRITICAL: 4,
                }.get(value, 0),
            )
            names = sorted({str(item["header"]) for item in weaknesses})
            return configuration_finding(
                ctx,
                "HTTP security configuration weaknesses were observed: "
                + ", ".join(names),
                severity=severity,
                impact=(
                    "Weak response-header or cookie configuration can increase the impact "
                    "of browser-side attacks."
                ),
                recommendation=(
                    "Review the listed headers and cookie attributes; fix them at the "
                    "gateway or application layer."
                ),
                evidence=evidence,
                assertions=[
                    {
                        "assertion": "configuration_weaknesses",
                        "findings": [
                            {
                                "header": item["header"],
                                "severity": item["severity"].value,
                                "detail": item["detail"],
                                "recommendation": item["recommendation"],
                            }
                            for item in weaknesses
                        ],
                        "observations": observations,
                    }
                ],
            )

        return passed(
            ctx,
            "no configuration weaknesses were observed in the checked headers",
            evidence=evidence,
            assertions=[
                {
                    "assertion": "configuration_observations",
                    "observations": observations,
                }
            ],
        )
