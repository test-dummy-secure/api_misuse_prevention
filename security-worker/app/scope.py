"""Scope and environment enforcement helpers.

The allowlist is intentionally strict: exact host match only, no wildcards.
An allowlist entry without a port matches every port on that host. An entry
with a port matches that host and that effective port only.
"""

from __future__ import annotations

import ipaddress
from urllib.parse import urlsplit

from .redaction import is_sensitive_key


class ScopeViolation(ValueError):
    """Raised when a scope declaration or target URL is not acceptable."""


def _canonical_host(host: str) -> str:
    host = host.strip().lower().rstrip(".")
    if not host:
        raise ScopeViolation("empty host in allow_hosts")
    if any(ch in host for ch in "/\\@?#*"):
        raise ScopeViolation(f"invalid host in allow_hosts: {host!r}")
    try:
        return str(ipaddress.ip_address(host))
    except ValueError:
        return host


def _split_allow_entry(entry: str) -> tuple[str, int | None]:
    entry = entry.strip()
    if not entry:
        raise ScopeViolation("empty allow_hosts entry")
    if any(ch.isspace() for ch in entry):
        raise ScopeViolation(f"whitespace in allow_hosts entry: {entry!r}")
    if "://" in entry:
        raise ScopeViolation(
            "allow_hosts entries must be host or host:port, not URLs"
        )
    if "/" in entry or "?" in entry or "#" in entry or "@" in entry:
        raise ScopeViolation(f"invalid allow_hosts entry: {entry!r}")

    if entry.startswith("["):
        parsed = urlsplit("//" + entry)
        if not parsed.hostname:
            raise ScopeViolation(f"invalid IPv6 allow_hosts entry: {entry!r}")
        host = _canonical_host(parsed.hostname)
        try:
            port = parsed.port
        except ValueError as exc:
            raise ScopeViolation(f"invalid port in allow_hosts: {entry!r}") from exc
        return host, port

    if entry.count(":") > 1:
        # Unbracketed IPv6 is ambiguous with a port.
        raise ScopeViolation(f"IPv6 allow_hosts entries must use brackets: {entry!r}")

    if entry.count(":") == 1:
        host_part, port_part = entry.rsplit(":", 1)
        try:
            port = int(port_part)
        except ValueError as exc:
            raise ScopeViolation(f"invalid port in allow_hosts: {entry!r}") from exc
        if not 1 <= port <= 65535:
            raise ScopeViolation(f"port out of range in allow_hosts: {entry!r}")
        return _canonical_host(host_part), port

    return _canonical_host(entry), None


def parse_allow_hosts(entries: list[str]) -> list[tuple[str, int | None]]:
    if not isinstance(entries, list) or not entries:
        raise ScopeViolation("allow_hosts must be a non-empty list")
    parsed: list[tuple[str, int | None]] = []
    seen: set[tuple[str, int | None]] = set()
    for entry in entries:
        if not isinstance(entry, str):
            raise ScopeViolation("allow_hosts entries must be strings")
        item = _split_allow_entry(entry)
        if item not in seen:
            seen.add(item)
            parsed.append(item)
    return parsed


def url_parts(url: str) -> tuple[str, str, int]:
    """Return (scheme, host, effective_port) for an absolute HTTP(S) URL."""
    try:
        parsed = urlsplit(url)
    except ValueError as exc:
        raise ScopeViolation("target URL could not be parsed") from exc
    if parsed.scheme.lower() not in {"http", "https"}:
        raise ScopeViolation("target URL must use http or https")
    if not parsed.hostname:
        raise ScopeViolation("target URL has no host")
    if parsed.username or parsed.password:
        raise ScopeViolation("credentials in target URL are not allowed")
    try:
        port = parsed.port
    except ValueError as exc:
        raise ScopeViolation("target URL has an invalid port") from exc
    scheme = parsed.scheme.lower()
    effective_port = port if port is not None else (443 if scheme == "https" else 80)
    return scheme, _canonical_host(parsed.hostname), effective_port


def host_is_allowed(url: str, allow_hosts: list[str]) -> bool:
    try:
        _scheme, host, port = url_parts(url)
        entries = parse_allow_hosts(allow_hosts)
    except ScopeViolation:
        return False

    for allowed_host, allowed_port in entries:
        if host != allowed_host:
            continue
        if allowed_port is None or allowed_port == port:
            return True
    return False


def scope_violation_reason(url: str, allow_hosts: list[str]) -> str | None:
    if host_is_allowed(url, allow_hosts):
        return None
    try:
        _scheme, host, _port = url_parts(url)
    except ScopeViolation as exc:
        return str(exc)
    return f"target host {host!r} is not in scope.allow_hosts"


def is_loopback_host(host: str) -> bool:
    if host.strip().lower() == "localhost":
        return True
    try:
        return ipaddress.ip_address(host).is_loopback
    except ValueError:
        return False


def is_environment_approved(
    environment: str | None, approved_environments: list[str]
) -> bool:
    if not environment or not approved_environments:
        return False
    target = environment.strip().lower()
    return target in {item.strip().lower() for item in approved_environments if item}


def sensitive_url_parameters(url: str) -> list[str]:
    """Return names of sensitive-looking query parameters with non-empty values."""
    try:
        query = urlsplit(url).query
    except ValueError:
        return []
    if not query:
        return []
    from urllib.parse import parse_qsl

    findings: list[str] = []
    for name, value in parse_qsl(query, keep_blank_values=True):
        if value and is_sensitive_key(name):
            findings.append(name)
    return findings
