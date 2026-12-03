"""Credential reference resolution.

Only environment-backed references of the form ``secret:env:NAME`` are
supported. Raw credentials in jobs, URLs, or evidence are rejected or redacted.
"""

from __future__ import annotations

import base64
import os
import re
from collections.abc import Mapping
from typing import Callable

SECRET_REF_PREFIX = "secret:env:"
_SECRET_REF_RE = re.compile(r"^secret:env:([A-Za-z_][A-Za-z0-9_]*)$")


class CredentialError(RuntimeError):
    """A credential reference is malformed, missing, or cannot be used."""


def is_secret_ref(value: object) -> bool:
    return isinstance(value, str) and _SECRET_REF_RE.fullmatch(value) is not None


def secret_env_name(value: str) -> str:
    match = _SECRET_REF_RE.fullmatch(value)
    if not match:
        raise CredentialError("credential reference must use secret:env:NAME")
    return match.group(1)


class CredentialStore:
    """Resolve references lazily and notify a redactor about secret values."""

    def __init__(
        self,
        environ: Mapping[str, str] | None = None,
        on_resolve: Callable[[str], None] | None = None,
    ) -> None:
        self._environ = environ if environ is not None else os.environ
        self._on_resolve = on_resolve
        self._cache: dict[str, str] = {}

    def resolve(self, ref: str) -> str:
        if ref in self._cache:
            return self._cache[ref]
        name = secret_env_name(ref)
        value = self._environ.get(name)
        if value is None or not value.strip():
            raise CredentialError(f"credential environment variable {name} is not set")
        secret = value.strip()
        self._cache[ref] = secret
        if self._on_resolve is not None:
            self._on_resolve(secret)
        return secret

    def header(
        self,
        ref: str,
        scheme: str | None = None,
        header_name: str = "Authorization",
    ) -> tuple[str, str]:
        secret = self.resolve(ref)
        selected = (scheme or "bearer").strip().lower()

        if selected == "bearer":
            value = secret if secret.lower().startswith("bearer ") else f"Bearer {secret}"
        elif selected == "basic":
            if secret.lower().startswith("basic "):
                value = secret
            else:
                encoded = base64.b64encode(secret.encode("utf-8")).decode("ascii")
                value = f"Basic {encoded}"
        elif selected in {"raw", "header"}:
            value = secret
        else:
            raise CredentialError(f"unsupported credential scheme: {selected!r}")

        if not header_name or any(char in header_name for char in "\r\n:"):
            raise CredentialError("invalid credential header name")
        if any(char in value for char in "\r\n"):
            raise CredentialError("credential contains a newline")
        return header_name, value
