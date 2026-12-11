"""Gateway policy audit (metadata-only).

This module never sends a request to the target API. It reviews the gateway
route metadata that was already collected during discovery and reports
conservative configuration weaknesses.

The checks are intentionally narrow: only facts that are present in the route
metadata are used. Missing gateway controls are reported as observations or
low-severity findings with an explicit note that an upstream layer may still
enforce them.
"""

from __future__ import annotations

import json
from typing import Any

from ..models import Evidence, Severity
from ._common import (
    configuration_finding,
    not_applicable,
    passed,
)
from .base import ModuleOutcome, SecurityModule

_AUTH_PLUGINS = {
    "key-auth",
    "jwt-auth",
    "basic-auth",
    "hmac-auth",
    "authz-keycloak",
    "openid-connect",
    "wolf-rbac",
    "cas-auth",
    "ldap-auth",
    "multi-auth",
}

_RATE_LIMIT_PLUGINS = {
    "limit-req",
    "limit-count",
    "limit-conn",
    "ai-rate-limiting",
}

_HIDE_CREDENTIAL_PLUGINS = {"key-auth", "jwt-auth", "basic-auth", "hmac-auth"}
_WRITE_METHODS = {"POST", "PUT", "PATCH", "DELETE"}

_SEVERITY_RANK = {
    Severity.INFORMATIONAL: 0,
    Severity.LOW: 1,
    Severity.MEDIUM: 2,
    Severity.HIGH: 3,
    Severity.CRITICAL: 4,
}


def _plugins(ctx) -> dict[str, Any] | None:
    """Return the gateway plugin map, or ``None`` when it was not supplied."""
    raw = ctx.metadata.get("gateway_plugins")
    if isinstance(raw, str):
        try:
            raw = json.loads(raw)
        except (TypeError, ValueError):
            return None
    if raw is None:
        return None
    if not isinstance(raw, dict):
        return None
    return {str(key).strip().lower(): value for key, value in raw.items() if str(key).strip()}


def _as_bool(value: Any) -> bool:
    if isinstance(value, bool):
        return value
    if isinstance(value, str):
        return value.strip().lower() in {"true", "yes", "1"}
    return bool(value)


def _methods(ctx) -> list[str]:
    raw = ctx.metadata.get("gateway_methods")
    if isinstance(raw, str):
        values = [item.strip() for item in raw.split(",")]
    elif isinstance(raw, (list, tuple)):
        values = [str(item).strip() for item in raw]
    else:
        values = []
    return [item.upper() for item in values if item]


def _check_plugins(plugins: dict[str, Any], ctx) -> tuple[list[dict[str, Any]], list[str]]:
    weaknesses: list[dict[str, Any]] = []
    observations: list[str] = []

    names = set(plugins.keys())
    exposure = str(ctx.metadata.get("gateway_exposure") or "unknown").strip().lower()
    methods = _methods(ctx)

    # Gateway-side executable code is a real risk regardless of exposure.
    for plugin in ("serverless-pre-function", "serverless-post-function"):
        if plugin in names:
            weaknesses.append(
                {
                    "control": plugin,
                    "severity": Severity.HIGH,
                    "detail": "A serverless function plugin executes code inside the gateway.",
                    "recommendation": "Remove the plugin unless it is required and reviewed.",
                }
            )

    # Authentication plugin presence.
    if not names.intersection(_AUTH_PLUGINS):
        if exposure == "external":
            weaknesses.append(
                {
                    "control": "authentication",
                    "severity": Severity.MEDIUM,
                    "detail": "No gateway authentication plugin is enabled on an externally exposed route.",
                    "recommendation": "Enable a gateway auth plugin (key-auth, jwt-auth, openid-connect) or confirm the upstream enforces authentication.",
                }
            )
        else:
            observations.append(
                "no gateway authentication plugin observed; the upstream may still enforce authentication"
            )

    # Do the auth plugins hide credentials before proxying upstream?
    for plugin in sorted(names.intersection(_HIDE_CREDENTIAL_PLUGINS)):
        config = plugins.get(plugin)
        if isinstance(config, dict) and not _as_bool(config.get("hide_credentials", False)):
            weaknesses.append(
                {
                    "control": "credentials_not_hidden",
                    "severity": Severity.LOW,
                    "detail": f"The {plugin} plugin does not hide credentials before proxying upstream.",
                    "recommendation": "Set hide_credentials=true unless the upstream requires the original credential.",
                }
            )

    # Rate limiting: the gateway may legitimately delegate this upstream, so
    # this is a low-severity finding rather than a definitive gap.
    if not names.intersection(_RATE_LIMIT_PLUGINS):
        weaknesses.append(
            {
                "control": "rate_limiting",
                "severity": Severity.LOW,
                "detail": "No gateway rate-limiting plugin is enabled on this route.",
                "recommendation": "Confirm rate limiting exists at the gateway or upstream, or add limit-req/limit-count.",
            }
        )

    # CORS configuration.
    cors = plugins.get("cors")
    if isinstance(cors, dict):
        allow_origins = cors.get("allow_origins", cors.get("allow_origin"))
        wildcard = allow_origins == "*" or (
            isinstance(allow_origins, str)
            and "*" in [item.strip() for item in allow_origins.split(",")]
        )
        allow_credential = _as_bool(cors.get("allow_credential", False))
        if wildcard and allow_credential:
            weaknesses.append(
                {
                    "control": "cors",
                    "severity": Severity.MEDIUM,
                    "detail": "Wildcard CORS origins are combined with credentials.",
                    "recommendation": "Use an explicit origin allowlist when credentials are allowed.",
                }
            )
        elif wildcard:
            weaknesses.append(
                {
                    "control": "cors",
                    "severity": Severity.LOW,
                    "detail": "CORS allows any origin.",
                    "recommendation": "Restrict allowed origins where the client set is known.",
                }
            )

    # Schema validation on write methods is recommended but may be upstream.
    if names.isdisjoint({"request-validation"}) and _WRITE_METHODS.intersection(methods):
        observations.append(
            "no request-validation plugin observed for a route that accepts write methods; the upstream may validate input"
        )

    # Presence-only observations.
    if "ip-restriction" in names:
        observations.append("ip-restriction plugin is enabled")
    if "proxy-rewrite" in names:
        observations.append("proxy-rewrite plugin is enabled; review the rewrite target")
    if "redirect" in names:
        observations.append("redirect plugin is enabled")

    return weaknesses, observations


class GatewayPolicyAuditModule(SecurityModule):
    key = "gateway_policy_audit"
    category = "Gateway Configuration"
    owasp = "API8:2023 Security Misconfiguration"
    metadata_only = True

    def applies(self, ctx) -> tuple[bool, str]:
        gateway_type = str(ctx.metadata.get("gateway_type") or "").strip().lower()
        if gateway_type and gateway_type != "apisix":
            return (
                False,
                f"gateway policy audit currently supports APISIX route metadata, not {gateway_type}",
            )
        if _plugins(ctx) is None:
            return False, "no gateway plugin metadata was supplied for this API"
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        plugins = _plugins(ctx)
        if plugins is None:
            return not_applicable(ctx, "no gateway plugin metadata was supplied for this API")

        if str(ctx.metadata.get("gateway_status") or "").strip().lower() == "disabled":
            return passed(
                ctx,
                "the route is disabled in the gateway; no policy enforcement is required while it is off",
                evidence=[
                    Evidence(
                        type="gateway_configuration",
                        assertions=[
                            {
                                "assertion": "route_disabled",
                                "gateway_status": "disabled",
                            }
                        ],
                    )
                ],
            )

        weaknesses, observations = _check_plugins(plugins, ctx)

        evidence = [
            Evidence(
                type="gateway_configuration",
                assertions=[
                    {
                        "assertion": "gateway_policy_review",
                        "plugins": sorted(plugins.keys()),
                        "weaknesses": [
                            {
                                "control": item["control"],
                                "severity": item["severity"].value,
                                "detail": item["detail"],
                            }
                            for item in weaknesses
                        ],
                        "observations": observations,
                    }
                ],
                metadata={
                    "path": ctx.metadata.get("gateway_path"),
                    "methods": _methods(ctx),
                    "exposure": ctx.metadata.get("gateway_exposure"),
                    "service": ctx.metadata.get("gateway_service"),
                },
            )
        ]

        if weaknesses:
            severity = max(
                (item["severity"] for item in weaknesses),
                key=lambda value: _SEVERITY_RANK.get(value, 0),
            )
            controls = sorted({str(item["control"]) for item in weaknesses})
            return configuration_finding(
                ctx,
                "gateway policy weaknesses were observed: " + ", ".join(controls),
                severity=severity,
                impact=(
                    "Missing or weak gateway controls can expose the API to "
                    "credential leakage, resource abuse or cross-origin access."
                ),
                recommendation=(
                    "Review the listed gateway controls. Confirm whether each is "
                    "enforced at the gateway or upstream before changing behaviour."
                ),
                evidence=evidence,
                assertions=evidence[0].assertions,
            )

        return passed(
            ctx,
            "no gateway policy weaknesses were observed in the supplied route metadata",
            evidence=evidence,
            assertions=evidence[0].assertions,
        )
