"""Job execution and result normalization."""

from __future__ import annotations

import json
import logging
from datetime import datetime
from typing import Any

from pydantic import ValidationError

from .config import Settings
from .context import TestContext
from .credentials import CredentialStore
from .http import (
    Cancelled,
    RateLimiter,
    RequestBudget,
    SafeHttpClient,
)
from .models import (
    Evidence,
    FindingClassification,
    Job,
    Result,
    Severity,
    Status,
    utc_now,
)
from .modules import select_module
from .modules.base import ModuleOutcome
from .modules._common import http_failure_outcome
from .redaction import Redactor
from .safety import validate_job_safety


class CancellationCheck:
    """Check the Redis cancellation key, failing closed on Redis errors."""

    def __init__(
        self,
        redis_client: Any | None,
        key: str,
        logger: logging.Logger,
    ) -> None:
        self._redis = redis_client
        self._key = key
        self._logger = logger

    def __call__(self) -> None:
        if self._redis is None:
            return
        try:
            if self._redis.exists(self._key):
                raise Cancelled("job cancelled by operator")
        except Cancelled:
            raise
        except Exception as exc:
            # A cancellation channel that cannot be read is treated as cancelled.
            raise Cancelled(
                "cancellation state unavailable; refusing to continue"
            ) from exc


class Runner:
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

    def process_payload(self, payload: Any) -> list[Result] | None:
        """Parse one raw queue payload and return publishable results.

        Returns ``None`` only when the payload has no usable run/result IDs, in
        which case there is nowhere to attach a result.
        """
        if isinstance(payload, (bytes, bytearray)):
            try:
                payload = bytes(payload).decode("utf-8")
            except UnicodeDecodeError:
                self.logger.warning("discarding job: payload is not valid UTF-8")
                return None

        if isinstance(payload, str):
            try:
                data = json.loads(payload)
            except (TypeError, ValueError):
                self.logger.warning("discarding job: payload is not valid JSON")
                return None
        else:
            data = payload

        if not isinstance(data, dict):
            self.logger.warning("discarding job: payload must be a JSON object")
            return None

        try:
            job = Job.model_validate(data)
        except ValidationError as exc:
            failure = self._validation_failure(data, exc)
            return [failure] if failure is not None else None

        result = self.run_job(job)
        if isinstance(result, list):
            return result
        return [result]

    def _validation_failure(self, data: dict[str, Any], exc: ValidationError) -> Result | None:
        run_id = data.get("assessment_run_id")
        result_id = data.get("assessment_result_id")
        if run_id is None or result_id is None:
            self.logger.warning(
                "discarding invalid job: assessment_run_id/assessment_result_id missing"
            )
            return None

        redactor = Redactor()
        details = []
        for item in exc.errors()[:10]:
            location = ".".join(str(part) for part in item.get("loc", ()))
            message = redactor.redact_text(str(item.get("msg", "invalid value")))
            details.append(f"{location}: {message}")
        now = utc_now()
        test = data.get("test") if isinstance(data.get("test"), dict) else {}
        reason = "invalid job contract; " + "; ".join(details)
        return Result(
            assessment_run_id=run_id,
            assessment_result_id=result_id,
            assessment_api_item_id=data.get("assessment_api_item_id"),
            status=Status.BLOCKED,
            finding_classification=FindingClassification.INCONCLUSIVE,
            severity=Severity.INFORMATIONAL,
            summary="job rejected because the contract was invalid",
            reason=redactor.redact_text(reason),
            started_at=now,
            finished_at=now,
            requests_sent=0,
            test_key=str(test.get("key")) if test.get("key") else None,
        )

    def run_job(self, job: Job) -> Result:
        redactor = Redactor()
        started_at = utc_now()
        requests_sent = 0

        try:
            reasons = validate_job_safety(job)
        except Exception as exc:  # defensive: never execute on a preflight error
            now = utc_now()
            return self._result(
                job,
                status=Status.BLOCKED,
                classification=FindingClassification.INCONCLUSIVE,
                severity=Severity.INFORMATIONAL,
                summary="safety preflight failed; job was not executed",
                reason=f"{type(exc).__name__}: {exc}",
                evidence=[],
                started_at=started_at,
                finished_at=now,
                requests_sent=0,
                redactor=redactor,
            )

        if reasons:
            now = utc_now()
            return self._result(
                job,
                status=Status.BLOCKED,
                classification=FindingClassification.INCONCLUSIVE,
                severity=Severity.INFORMATIONAL,
                summary="job blocked by safety policy",
                reason="; ".join(reasons)[:4000],
                evidence=[],
                started_at=started_at,
                finished_at=now,
                requests_sent=0,
                redactor=redactor,
            )

        module = select_module(job)
        if module is None:
            now = utc_now()
            return self._result(
                job,
                status=Status.NOT_TESTED,
                classification=FindingClassification.INFORMATIONAL,
                severity=Severity.INFORMATIONAL,
                summary=(
                    "no security module is registered for this test key/category"
                ),
                reason=f"test key={job.test.key!r} category={job.test.category!r}",
                evidence=[],
                started_at=started_at,
                finished_at=now,
                requests_sent=0,
                redactor=redactor,
            )

        if job.mode.strip().lower() == "metadata" and not getattr(module, "metadata_only", False):
            now = utc_now()
            return self._result(
                job,
                status=Status.BLOCKED,
                classification=FindingClassification.INCONCLUSIVE,
                severity=Severity.INFORMATIONAL,
                summary="metadata mode only permits metadata-only modules",
                reason=(
                    f"module {getattr(module, 'key', 'unknown')!r} sends target traffic "
                    "and is not allowed in metadata mode"
                ),
                evidence=[],
                started_at=started_at,
                finished_at=now,
                requests_sent=0,
                redactor=redactor,
            )

        cancellation = CancellationCheck(
            self.redis,
            f"{self.settings.cancel_key_prefix}{job.assessment_run_id}",
            self.logger,
        )
        credentials = CredentialStore(on_resolve=redactor.add_secret)
        budget = RequestBudget(maximum=job.scope.max_requests)
        rate_limiter = RateLimiter(job.scope.rate_limit_per_second)

        client = SafeHttpClient(
            job=job,
            settings=self.settings,
            budget=budget,
            rate_limiter=rate_limiter,
            redactor=redactor,
            cancel_check=cancellation,
            logger=self.logger,
        )

        ctx = TestContext(
            job=job,
            http=client,
            credentials=credentials,
            redactor=redactor,
            logger=self.logger,
        )
        try:
            # Preflight when auth headers/credential were supplied: fail clearly on 401/403.
            # Metadata-only jobs send no traffic, so they skip the preflight.
            if job.api.headers and job.mode.strip().lower() != "metadata":
                try:
                    preflight = client.request(job.api.method, job.api.url)
                    if preflight.status_code in (401, 403):
                        outcome = ModuleOutcome(
                            status=Status.BLOCKED,
                            classification=FindingClassification.INCONCLUSIVE,
                            severity=Severity.INFORMATIONAL,
                            summary="authentication preflight failed (credential missing/invalid for target API)",
                            reason=f"Preflight returned HTTP {preflight.status_code} with supplied auth headers.",
                        )
                        requests_sent = budget.sent
                        finished_at = utc_now()
                        result = self._result(job, status=outcome.status, classification=outcome.classification, severity=outcome.severity, summary=outcome.summary, impact=outcome.impact, recommendation=outcome.recommendation, reason=outcome.reason, evidence=outcome.evidence, started_at=started_at, finished_at=finished_at, requests_sent=requests_sent, redactor=redactor)
                        return [result]
                except Exception:
                    # Fall back to normal module execution; module will report inconclusive/blocked as needed.
                    pass

            applicable, reason = module.applies(ctx)
            if not applicable:
                outcome = self._not_applicable(job, reason)
            else:
                outcome = module.run(ctx)
            requests_sent = budget.sent
        except Cancelled as exc:
            requests_sent = budget.sent
            outcome = http_failure_outcome(ctx, exc)
        except Exception as exc:
            requests_sent = budget.sent
            # Do not log a traceback: exception text can contain target details.
            self.logger.error(
                "module %s failed: %s",
                getattr(module, "key", "unknown"),
                type(exc).__name__,
            )
            outcome = http_failure_outcome(ctx, exc)
        finally:
            client.close()

        finished_at = utc_now()
        result = self._result(
            job,
            status=outcome.status,
            classification=outcome.classification,
            severity=outcome.severity,
            summary=outcome.summary,
            impact=outcome.impact,
            recommendation=outcome.recommendation,
            reason=outcome.reason,
            evidence=outcome.evidence,
            started_at=started_at,
            finished_at=finished_at,
            requests_sent=requests_sent,
            redactor=redactor,
        )
        self.logger.info(
            "job finished test=%s status=%s classification=%s requests=%d",
            job.test.key,
            result.status.value,
            result.finding_classification.value,
            result.requests_sent,
        )
        extra_results = []
        for extra in getattr(outcome, "extra_results", []) or []:
            if isinstance(extra, Result):
                extra_payload = extra.model_copy(update={
                    "assessment_run_id": job.assessment_run_id,
                    "assessment_result_id": None,
                    "assessment_api_item_id": job.assessment_api_item_id,
                    "started_at": extra.started_at or started_at,
                    "finished_at": extra.finished_at or finished_at,
                    "requests_sent": extra.requests_sent or 0,
                })
                safe_evidence = [_redact_evidence(redactor, item) for item in (extra_payload.evidence or [])]
                classification, severity = _clamp(extra_payload.finding_classification, extra_payload.severity, extra_payload.status, safe_evidence)
                extra_results.append(extra_payload.model_copy(update={
                    "summary": redactor.redact_text(extra_payload.summary or "")[:8000],
                    "impact": redactor.redact_text(extra_payload.impact or "")[:8000],
                    "recommendation": redactor.redact_text(extra_payload.recommendation or "")[:8000],
                    "reason": redactor.redact_text(extra_payload.reason)[:4000] if extra_payload.reason else None,
                    "evidence": safe_evidence,
                    "finding_classification": classification,
                    "severity": severity,
                }))
        if extra_results:
            # Publish the summary row plus each ZAP alert as its own result row.
            return [result, *extra_results]
        return result

    @staticmethod
    def _not_applicable(job: Job, reason: str):
        from .modules.base import ModuleOutcome

        return ModuleOutcome(
            status=Status.NOT_APPLICABLE,
            classification=FindingClassification.INFORMATIONAL,
            severity=Severity.INFORMATIONAL,
            summary=reason or "module is not applicable to this job",
            reason=reason or None,
        )

    @staticmethod
    def _result(
        job: Job,
        *,
        status: Status,
        classification: FindingClassification,
        severity: Severity,
        summary: str,
        started_at: datetime,
        finished_at: datetime,
        redactor: Redactor,
        impact: str = "",
        recommendation: str = "",
        reason: str | None = None,
        evidence: list[Evidence] | None = None,
        requests_sent: int = 0,
    ) -> Result:
        safe_evidence = [_redact_evidence(redactor, item) for item in (evidence or [])]
        classification, severity = _clamp(classification, severity, status, safe_evidence)

        return Result(
            assessment_run_id=job.assessment_run_id,
            assessment_result_id=job.assessment_result_id,
            assessment_api_item_id=job.assessment_api_item_id,
            status=status,
            finding_classification=classification,
            severity=severity,
            summary=redactor.redact_text(summary or "")[:8000],
            impact=redactor.redact_text(impact or "")[:8000],
            recommendation=redactor.redact_text(recommendation or "")[:8000],
            reason=redactor.redact_text(reason)[:4000] if reason else None,
            evidence=safe_evidence,
            started_at=started_at,
            finished_at=finished_at,
            requests_sent=max(0, int(requests_sent)),
            test_key=job.test.key,
        )


def _redact_evidence(redactor: Redactor, item: Evidence) -> Evidence:
    return Evidence(
        type=str(item.type)[:120],
        request_redacted=redactor.redact_json(item.request_redacted),
        response_redacted=redactor.redact_json(item.response_redacted),
        assertions=redactor.redact_json(item.assertions),
        metadata=redactor.redact_json(item.metadata),
    )


def _clamp(
    classification: FindingClassification,
    severity: Severity,
    status: Status,
    evidence: list[Evidence],
) -> tuple[FindingClassification, Severity]:
    """Apply final result invariants so a status cannot overclaim a finding."""
    if status in {Status.PASSED, Status.NOT_APPLICABLE, Status.NOT_TESTED}:
        return FindingClassification.INFORMATIONAL, Severity.INFORMATIONAL

    if status in {Status.INCONCLUSIVE, Status.BLOCKED}:
        return FindingClassification.INCONCLUSIVE, Severity.INFORMATIONAL

    if status in {Status.PENDING, Status.RUNNING}:
        return FindingClassification.INCONCLUSIVE, Severity.INFORMATIONAL

    if status == Status.FAILED:
        if classification == FindingClassification.VERIFIED and not evidence:
            classification = FindingClassification.POTENTIAL
        if classification == FindingClassification.VERIFIED and not any(
            item.request_redacted or item.response_redacted for item in evidence
        ):
            classification = FindingClassification.POTENTIAL
        if classification in {
            FindingClassification.INFORMATIONAL,
            FindingClassification.INCONCLUSIVE,
        }:
            return classification, Severity.INFORMATIONAL
        if severity == Severity.INFORMATIONAL:
            severity = Severity.LOW
        return classification, severity

    return FindingClassification.INCONCLUSIVE, Severity.INFORMATIONAL
