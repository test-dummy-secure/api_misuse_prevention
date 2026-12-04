"""Environment-backed worker configuration.

No secret values are logged or included in repr(). Validation is intentionally
limited to safe, conservative bounds; connection health is checked at runtime.
"""

from __future__ import annotations

import os
from dataclasses import dataclass, field


def _env_str(name: str, default: str) -> str:
    value = os.getenv(name)
    return value.strip() if value is not None and value.strip() else default


def _env_optional(name: str) -> str | None:
    value = os.getenv(name)
    return value.strip() if value is not None and value.strip() else None


def _env_bool(name: str, default: bool) -> bool:
    raw = os.getenv(name)
    if raw is None:
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


def _env_int(name: str, default: int, minimum: int, maximum: int) -> int:
    raw = os.getenv(name)
    if raw is None:
        return default
    try:
        value = int(raw.strip())
    except ValueError:
        return default
    return min(max(value, minimum), maximum)


def _env_float(name: str, default: float, minimum: float, maximum: float) -> float:
    raw = os.getenv(name)
    if raw is None:
        return default
    try:
        value = float(raw.strip())
    except ValueError:
        return default
    return min(max(value, minimum), maximum)


def load_environment(env_file: str | None = None) -> None:
    """Optionally load a local .env file. Missing python-dotenv is fine."""
    try:
        from dotenv import load_dotenv
    except Exception:
        return
    try:
        load_dotenv(dotenv_path=env_file, override=False)
    except Exception:
        # Configuration failure is handled by the caller; never print values.
        return


@dataclass(frozen=True)
class Settings:
    redis_url: str = field(default="redis://redis:6379/0", repr=False)
    jobs_queue: str = "security:jobs"
    results_list: str = "security:results"
    cancel_key_prefix: str = "security:cancel:"
    internal_url: str | None = None
    internal_token: str | None = field(default=None, repr=False)
    result_delivery: str = "redis"
    verify_tls: bool = True
    max_job_duration_seconds: int = 300
    max_response_bytes: int = 65_536
    request_connect_timeout_seconds: float = 10.0
    blpop_timeout_seconds: int = 5
    result_post_timeout_seconds: float = 10.0
    log_level: str = "INFO"
    user_agent: str = "SecureAPI-Assessment-Worker/0.1 (authorized-testing)"
    zap_api_url: str | None = None
    zap_api_key: str | None = field(default=None, repr=False)

    @classmethod
    def from_env(cls) -> "Settings":
        internal_url = _env_optional("LARAVEL_INTERNAL_URL")
        internal_token = _env_optional("INTERNAL_TOKEN") or _env_optional(
            "LARAVEL_INTERNAL_TOKEN"
        )

        delivery = _env_str("SECURITY_RESULT_DELIVERY", "").lower()
        if not delivery:
            delivery = "both" if internal_url else "redis"
        if delivery not in {"redis", "http", "both"}:
            delivery = "redis"

        return cls(
            redis_url=_env_str("REDIS_URL", "redis://redis:6379/0"),
            jobs_queue=_env_str("SECURITY_JOBS_QUEUE", "security:jobs"),
            results_list=_env_str("SECURITY_RESULTS_LIST", "security:results"),
            cancel_key_prefix=_env_str(
                "SECURITY_CANCEL_KEY_PREFIX", "security:cancel:"
            ),
            internal_url=internal_url,
            internal_token=internal_token,
            result_delivery=delivery,
            verify_tls=_env_bool("SECURITY_HTTP_VERIFY_TLS", True),
            max_job_duration_seconds=_env_int(
                "SECURITY_MAX_JOB_DURATION_SECONDS", 300, 10, 1800
            ),
            max_response_bytes=_env_int(
                "SECURITY_MAX_RESPONSE_BYTES", 65_536, 1024, 1_048_576
            ),
            request_connect_timeout_seconds=_env_float(
                "SECURITY_REQUEST_CONNECT_TIMEOUT_SECONDS", 10.0, 1.0, 60.0
            ),
            blpop_timeout_seconds=_env_int("SECURITY_BLPOP_TIMEOUT_SECONDS", 5, 1, 60),
            result_post_timeout_seconds=_env_float(
                "SECURITY_RESULT_POST_TIMEOUT_SECONDS", 10.0, 1.0, 60.0
            ),
            log_level=_env_str("SECURITY_LOG_LEVEL", "INFO").upper(),
            user_agent=_env_str(
                "SECURITY_HTTP_USER_AGENT",
                "SecureAPI-Assessment-Worker/0.1 (authorized-testing)",
            ),
            zap_api_url=_env_optional("ZAP_API_URL"),
            zap_api_key=_env_optional("ZAP_API_KEY"),
        )

    @property
    def http_delivery_requested(self) -> bool:
        return self.result_delivery in {"http", "both"}

    @property
    def http_delivery_enabled(self) -> bool:
        return (
            self.http_delivery_requested
            and bool(self.internal_url)
            and bool(self.internal_token)
        )

    @property
    def redis_delivery_enabled(self) -> bool:
        return self.result_delivery in {"redis", "both"} or not self.http_delivery_enabled
