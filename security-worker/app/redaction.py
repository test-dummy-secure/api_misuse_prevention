"""Evidence redaction.

This module is deliberately stdlib-only so its unit tests can run without the
worker's runtime dependencies. Redaction is best-effort defense in depth; the
primary control is that credentials are only accepted as secret references.
"""

from __future__ import annotations

import re
from collections.abc import Iterable, Mapping
from typing import Any
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit

REDACTED = "[REDACTED]"
REDACTED_SECRET = "[REDACTED_SECRET]"
REDACTED_TOKEN = "[REDACTED_TOKEN]"
REDACTED_EMAIL = "[REDACTED_EMAIL]"
REDACTED_SSN = "[REDACTED_SSN]"
REDACTED_CARD = "[REDACTED_CARD]"
REDACTED_JWT = "[REDACTED_JWT]"
REDACTED_PRIVATE_KEY = "[REDACTED_PRIVATE_KEY]"

_EXACT_SENSITIVE_KEYS = {
    "auth",
    "cookie",
    "cookies",
    "credential",
    "credentials",
    "cvv",
    "cvc",
    "jwt",
    "key",
    "passwd",
    "password",
    "pin",
    "pwd",
    "secret",
    "setcookie",
    "ssn",
    "token",
}

_SENSITIVE_KEY_TOKENS = (
    "authorization",
    "cookie",
    "password",
    "passwd",
    "secret",
    "token",
    "credential",
    "apikey",
    "accesskey",
    "privatekey",
    "sessionid",
    "clientsecret",
    "refreshtoken",
    "idtoken",
    "socialsecurity",
    "creditcard",
    "cardnumber",
    "dateofbirth",
    "email",
    "phone",
    "address",
    "ipaddress",
)

_SENSITIVE_HEADER_NAMES = {
    "authorization",
    "cookie",
    "proxy-authorization",
    "set-cookie",
    "x-api-key",
    "x-auth-token",
}


def _normalise_key(key: str) -> str:
    return re.sub(r"[^a-z0-9]", "", str(key).lower())


def is_sensitive_key(key: str | None) -> bool:
    if key is None:
        return False
    normalised = _normalise_key(key)
    if not normalised:
        return False
    if normalised in _EXACT_SENSITIVE_KEYS:
        return True
    return any(token in normalised for token in _SENSITIVE_KEY_TOKENS)


def is_sensitive_header(name: str) -> bool:
    return name.strip().lower() in _SENSITIVE_HEADER_NAMES or is_sensitive_key(name)


_JWT_RE = re.compile(
    r"\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b"
)
_BEARER_RE = re.compile(
    r"(?i)\b(Bearer|Basic|Token)\s+[A-Za-z0-9._~+/=-]{6,}"
)
_HEADER_LINE_RE = re.compile(
    r"(?im)^(authorization|cookie|set-cookie|x-api-key|proxy-authorization)\s*:\s*.*$"
)
_EMAIL_RE = re.compile(r"\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b")
_SSN_RE = re.compile(r"\b\d{3}-\d{2}-\d{4}\b")
_CARD_RE = re.compile(r"\b(?:\d[ -]*?){13,19}\b")
_PRIVATE_KEY_RE = re.compile(
    r"-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----",
    re.DOTALL,
)
_QUERY_SECRET_RE = re.compile(
    r"(?i)([?&](?:token|access_token|refresh_token|api_key|apikey|key|password|passwd|secret|sig|signature)=)[^&#\s]+"
)
_PASSWORD_ASSIGNMENT_RE = re.compile(
    r"(?i)\b(password|passwd|pwd|secret|api_key|apikey|access_token|refresh_token)\b(\s*[=:]\s*)([^\s&,;\"']+)"
)
_LONG_TOKEN_RE = re.compile(r"\b[A-Za-z0-9_-]{40,}\b")


def _luhn_valid(digits: str) -> bool:
    if not digits.isdigit() or not 13 <= len(digits) <= 19:
        return False
    total = 0
    parity = len(digits) % 2
    for index, char in enumerate(digits):
        value = int(char)
        if index % 2 == parity:
            value *= 2
            if value > 9:
                value -= 9
        total += value
    return total % 10 == 0


def _redact_cards(text: str) -> str:
    def replace(match: re.Match[str]) -> str:
        digits = re.sub(r"\D", "", match.group(0))
        return REDACTED_CARD if _luhn_valid(digits) else match.group(0)

    return _CARD_RE.sub(replace, text)


def pii_kinds(text: str) -> set[str]:
    """Return coarse PII categories detected in a string. Values are not stored."""
    kinds: set[str] = set()
    if _EMAIL_RE.search(text):
        kinds.add("email")
    if _SSN_RE.search(text):
        kinds.add("ssn")
    for match in _CARD_RE.finditer(text):
        if _luhn_valid(re.sub(r"\D", "", match.group(0))):
            kinds.add("payment_card")
            break
    return kinds


class Redactor:
    """Stateful redactor that also masks literal registered secret values."""

    def __init__(self) -> None:
        self._secrets: set[str] = set()

    def add_secret(self, secret: str | None) -> None:
        if isinstance(secret, str) and len(secret) >= 4:
            self._secrets.add(secret)

    def redact_text(self, value: str) -> str:
        if not isinstance(value, str) or not value:
            return value

        text = value
        for secret in sorted(self._secrets, key=len, reverse=True):
            text = text.replace(secret, REDACTED_SECRET)

        text = _PRIVATE_KEY_RE.sub(REDACTED_PRIVATE_KEY, text)
        text = _JWT_RE.sub(REDACTED_JWT, text)
        text = _BEARER_RE.sub(lambda m: f"{m.group(1)} {REDACTED_TOKEN}", text)
        text = _HEADER_LINE_RE.sub(lambda m: f"{m.group(1)}: {REDACTED}", text)
        text = _EMAIL_RE.sub(REDACTED_EMAIL, text)
        text = _SSN_RE.sub(REDACTED_SSN, text)
        text = _redact_cards(text)
        text = _QUERY_SECRET_RE.sub(lambda m: f"{m.group(1)}{REDACTED}", text)
        text = _PASSWORD_ASSIGNMENT_RE.sub(
            lambda m: f"{m.group(1)}{m.group(2)}{REDACTED}", text
        )
        text = _LONG_TOKEN_RE.sub(REDACTED_TOKEN, text)
        return text

    def redact_value(self, value: Any, key: str | None = None, depth: int = 0) -> Any:
        if depth > 12:
            return "[TRUNCATED]"
        if key is not None and is_sensitive_key(key):
            return REDACTED
        if value is None or isinstance(value, (bool, int, float)):
            return value
        if isinstance(value, str):
            return self.redact_text(value)
        if isinstance(value, (bytes, bytearray)):
            return self.redact_text(bytes(value).decode("utf-8", errors="replace"))
        if isinstance(value, Mapping):
            return {
                str(k): self.redact_value(v, key=str(k), depth=depth + 1)
                for k, v in value.items()
            }
        if isinstance(value, (list, tuple, set)):
            return [self.redact_value(item, key=None, depth=depth + 1) for item in value]
        return self.redact_text(str(value))

    def redact_headers(
        self, headers: Mapping[str, Any] | Iterable[tuple[str, Any]] | None
    ) -> dict[str, Any]:
        if not headers:
            return {}
        items = headers.items() if isinstance(headers, Mapping) else headers
        result: dict[str, Any] = {}
        for name, value in items:
            header_name = str(name)
            lowered = header_name.lower()
            if lowered in _SENSITIVE_HEADER_NAMES or is_sensitive_key(header_name):
                result[lowered] = REDACTED
            elif lowered == "location":
                result[lowered] = self.redact_url(str(value))
            else:
                result[lowered] = self.redact_text(str(value))
        return result

    def redact_url(self, url: str) -> str:
        if not isinstance(url, str) or not url:
            return url
        try:
            parsed = urlsplit(url)
        except ValueError:
            return self.redact_text(url)

        netloc = parsed.netloc
        if parsed.username or parsed.password:
            host = parsed.hostname or ""
            if ":" in host and not host.startswith("["):
                host = f"[{host}]"
            port = f":{parsed.port}" if parsed.port else ""
            netloc = f"{host}{port}"

        query_pairs: list[tuple[str, str]] = []
        for name, value in parse_qsl(parsed.query, keep_blank_values=True):
            if is_sensitive_key(name):
                query_pairs.append((name, REDACTED))
            else:
                query_pairs.append((name, self.redact_text(value)))

        return urlunsplit(
            (
                parsed.scheme,
                netloc,
                parsed.path,
                urlencode(query_pairs),
                self.redact_text(parsed.fragment),
            )
        )

    def redact_json(self, value: Any) -> Any:
        return self.redact_value(value)

    def redact_request(
        self,
        method: str,
        url: str,
        headers: Mapping[str, Any] | Iterable[tuple[str, Any]] | None,
        body: str | bytes | Mapping[str, Any] | None,
        *,
        body_truncated: bool = False,
    ) -> dict[str, Any]:
        if isinstance(body, (bytes, bytearray)):
            body_text: str | None = bytes(body).decode("utf-8", errors="replace")
        elif isinstance(body, Mapping):
            body_text = None
        elif isinstance(body, str):
            body_text = body
        else:
            body_text = None

        redacted_body: Any = None
        if isinstance(body, Mapping):
            redacted_body = self.redact_value(body)
        elif body_text is not None:
            redacted_body = self.redact_text(body_text[:8192])
            body_truncated = body_truncated or len(body_text) > 8192

        return {
            "method": method.upper(),
            "url": self.redact_url(url),
            "headers": self.redact_headers(headers),
            "body": redacted_body,
            "body_truncated": body_truncated,
        }

    def redact_response(
        self,
        status: int,
        headers: Mapping[str, Any] | Iterable[tuple[str, Any]] | None,
        body: str | bytes | None,
        *,
        truncated: bool = False,
    ) -> dict[str, Any]:
        if isinstance(body, (bytes, bytearray)):
            body_text: str | None = bytes(body).decode("utf-8", errors="replace")
        elif isinstance(body, str):
            body_text = body
        else:
            body_text = None

        return {
            "status": status,
            "headers": self.redact_headers(headers),
            "body": self.redact_text(body_text[:8192]) if body_text is not None else None,
            "body_truncated": truncated or (body_text is not None and len(body_text) > 8192),
        }


def redact_headers(headers: Mapping[str, Any] | Iterable[tuple[str, Any]] | None) -> dict[str, Any]:
    return Redactor().redact_headers(headers)


def redact_json(value: Any) -> Any:
    return Redactor().redact_json(value)


def redact_url(url: str) -> str:
    return Redactor().redact_url(url)


def redact_text(value: str) -> str:
    return Redactor().redact_text(value)
