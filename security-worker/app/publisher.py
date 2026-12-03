"""Result delivery to Redis and/or the Laravel internal endpoint."""

from __future__ import annotations

import json
import logging
from dataclasses import dataclass, field
from typing import Any

import httpx

from .config import Settings
from .models import Result


@dataclass
class PublishReport:
    redis: bool | None = None
    http: bool | None = None
    errors: list[str] = field(default_factory=list)

    @property
    def ok(self) -> bool:
        return not self.errors


class ResultPublisher:
    def __init__(
        self,
        settings: Settings,
        *,
        redis_client: Any | None = None,
        logger: logging.Logger | None = None,
    ) -> None:
        self.settings = settings
        self.redis = redis_client
        self.logger = logger or logging.getLogger(__name__)

    def publish(self, result: Result) -> PublishReport:
        report = PublishReport()
        try:
            payload = result.model_dump(mode="json")
        except Exception as exc:
            report.errors.append(f"result serialization failed: {type(exc).__name__}")
            self.logger.error("result serialization failed: %s", type(exc).__name__)
            return report

        if self.settings.redis_delivery_enabled:
            report.redis = self._publish_redis(payload, report)

        if self.settings.http_delivery_requested:
            if not self.settings.internal_url:
                report.errors.append("http delivery requested but LARAVEL_INTERNAL_URL is unset")
            elif not self.settings.internal_token:
                report.errors.append("http delivery requested but INTERNAL_TOKEN is unset")
            else:
                report.http = self._publish_http(payload, report)

        if report.errors:
            self.logger.error(
                "result delivery incomplete for result id %s: %s",
                result.assessment_result_id,
                "; ".join(report.errors),
            )
        return report

    def _publish_redis(self, payload: dict[str, Any], report: PublishReport) -> bool:
        if self.redis is None:
            report.errors.append("redis delivery requested but no Redis client is configured")
            return False
        try:
            serialized = json.dumps(payload, separators=(",", ":"), ensure_ascii=False)
            self.redis.rpush(self.settings.results_list, serialized)
            return True
        except Exception as exc:
            report.errors.append(f"redis delivery failed: {type(exc).__name__}")
            self.logger.error("redis result delivery failed: %s", type(exc).__name__)
            return False

    def _publish_http(self, payload: dict[str, Any], report: PublishReport) -> bool:
        url = self.settings.internal_url
        token = self.settings.internal_token
        if not url or not token:
            report.errors.append("http delivery configuration is incomplete")
            return False

        try:
            with httpx.Client(
                follow_redirects=False,
                trust_env=False,
                verify=self.settings.verify_tls,
                timeout=httpx.Timeout(self.settings.result_post_timeout_seconds),
                headers={
                    "X-INTERNAL-TOKEN": token,
                    "User-Agent": self.settings.user_agent,
                    "Accept": "application/json",
                },
            ) as client:
                response = client.post(url, json=payload)
            if 200 <= response.status_code < 300:
                return True
            report.errors.append(
                f"http result delivery returned status {response.status_code}"
            )
            return False
        except Exception as exc:
            report.errors.append(f"http result delivery failed: {type(exc).__name__}")
            self.logger.error("http result delivery failed: %s", type(exc).__name__)
            return False
