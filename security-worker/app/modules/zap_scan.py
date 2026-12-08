"""OWASP ZAP scan module - passive and active scan support via ZAP API."""

from __future__ import annotations

import time
from typing import Any

import httpx

from ..models import Evidence, FindingClassification, Result, Severity, Status, utc_now
from .base import ModuleOutcome, SecurityModule


ZAP_RISK_TO_SEVERITY = {
    "3": Severity.HIGH,
    "2": Severity.MEDIUM,
    "1": Severity.LOW,
    "0": Severity.INFORMATIONAL,
    "high": Severity.HIGH,
    "medium": Severity.MEDIUM,
    "low": Severity.LOW,
    "informational": Severity.INFORMATIONAL,
    "info": Severity.INFORMATIONAL,
}

ZAP_CONFIDENCE_TO_CLASSIFICATION = {
    "3": FindingClassification.POTENTIAL,  # High confidence
    "2": FindingClassification.POTENTIAL,  # Medium
    "1": FindingClassification.POTENTIAL,  # Low
    "0": FindingClassification.INFORMATIONAL,  # False Positive-ish
    "high": FindingClassification.POTENTIAL,
    "medium": FindingClassification.POTENTIAL,
    "low": FindingClassification.POTENTIAL,
    "informational": FindingClassification.INFORMATIONAL,
    "false positive": FindingClassification.INFORMATIONAL,
}


class ZapScanModule(SecurityModule):
    key = "zap.scan"
    category = "zap"
    owasp = "API8:2023"

    def applies(self, ctx) -> tuple[bool, str]:
        settings = getattr(ctx.http, "settings", None)
        zap_url = getattr(settings, "zap_api_url", None) if settings else None
        if not zap_url:
            return False, "ZAP_API_URL is not configured; ZAP scan cannot run."
        return True, ""

    def run(self, ctx) -> ModuleOutcome:
        settings = ctx.http.settings
        zap_url = (settings.zap_api_url or "").rstrip("/")
        zap_key = settings.zap_api_key or ""
        target = ctx.api.url
        is_active = "active" in ctx.job.test.key.lower()

        if is_active and not ctx.job.explicitly_approved:
            return ModuleOutcome(
                status=Status.BLOCKED,
                classification=FindingClassification.INCONCLUSIVE,
                severity=Severity.INFORMATIONAL,
                summary="ZAP active scan requires explicit approval.",
                reason="explicit approval missing for active scan",
            )

        started = utc_now()
        auth_headers = {str(k): str(v) for k, v in (ctx.job.api.headers or {}).items() if v is not None and str(v) != ""}
        replacer_ids: list[str] = []
        try:
            with httpx.Client(
                trust_env=False,
                timeout=httpx.Timeout(30.0, connect=10.0),
                headers={"Accept": "application/json"},
            ) as client:
                self._zap_check(client, zap_url, zap_key)
                ctx.check_cancelled()

                # Best-effort: inject auth headers into ZAP-originated requests (spider/active/passive).
                for hk, hv in auth_headers.items():
                    rule_id = self._add_replacer_rule(client, zap_url, zap_key, hk, hv)
                    if rule_id:
                        replacer_ids.append(rule_id)

                # Send an authenticated request through ZAP so passive scan sees it.
                sent = self._send_request_with_headers(client, zap_url, zap_key, ctx.api.method, target, auth_headers)
                if not sent:
                    # Fallback: access URL (no custom headers support).
                    self._zap_action(client, zap_url, zap_key, "core/action/accessUrl/", {
                        "url": target,
                        "followRedirects": "true",
                    })
                ctx.check_cancelled()

                # Light spider to discover linked resources on same target (bounded).
                self._run_spider(client, zap_url, zap_key, target, ctx, max_seconds=min(60, int(ctx.job.scope.timeout_seconds / 3)))

                # Wait for passive scan to finish.
                self._wait_passive(client, zap_url, zap_key, ctx, max_seconds=min(120, int(ctx.job.scope.timeout_seconds / 2)))

                alerts = []
                if is_active:
                    self._run_active_scan(client, zap_url, zap_key, target, ctx, max_seconds=min(180, int(ctx.job.scope.timeout_seconds - 30)))
                    self._wait_passive(client, zap_url, zap_key, ctx, max_seconds=60)

                alerts = self._get_alerts(client, zap_url, zap_key, target)
        except Exception as exc:
            return ModuleOutcome(
                status=Status.INCONCLUSIVE,
                classification=FindingClassification.INCONCLUSIVE,
                severity=Severity.INFORMATIONAL,
                summary="ZAP scan failed or was interrupted.",
                reason=f"{type(exc).__name__}: {str(exc)[:500]}",
            )
        finally:
            if replacer_ids:
                try:
                    with httpx.Client(trust_env=False, timeout=httpx.Timeout(10.0, connect=5.0), headers={"Accept": "application/json"}) as cleanup_client:
                        for rid in replacer_ids:
                            self._remove_replacer_rule(cleanup_client, zap_url, zap_key, rid)
                except Exception:
                    pass

        return self._build_outcome(ctx, alerts, started, is_active)

    def _zap_check(self, client: httpx.Client, zap_url: str, zap_key: str) -> None:
        resp = client.get(f"{zap_url}/JSON/core/view/version/", params={"apikey": zap_key})
        resp.raise_for_status()

    def _zap_action(self, client: httpx.Client, zap_url: str, zap_key: str, path: str, params: dict[str, Any]) -> dict[str, Any]:
        p = {"apikey": zap_key, **params}
        resp = client.get(f"{zap_url}/JSON/{path.lstrip('/')}" if not path.startswith("core/") else f"{zap_url}/JSON/{path.lstrip('/')}", params=p)
        # Handle both /JSON/core/action/... and /JSON/...
        resp.raise_for_status()
        try:
            return resp.json()
        except Exception:
            return {}

    def _zap_get(self, client: httpx.Client, zap_url: str, zap_key: str, path: str, params: dict[str, Any] | None = None) -> dict[str, Any]:
        p = {"apikey": zap_key, **(params or {})}
        url = f"{zap_url}/JSON/{path.lstrip('/')}"
        resp = client.get(url, params=p)
        resp.raise_for_status()
        return resp.json()

    def _run_spider(self, client: httpx.Client, zap_url: str, zap_key: str, target: str, ctx, max_seconds: int = 60) -> None:
        try:
            data = self._zap_get(client, zap_url, zap_key, "spider/action/scan/", {"url": target, "maxChildren": "10", "recurse": "false"})
            scan_id = data.get("scan")
            if scan_id is None:
                return
            deadline = time.time() + max(10, max_seconds)
            while time.time() < deadline:
                ctx.check_cancelled()
                status = self._zap_get(client, zap_url, zap_key, "spider/view/status/", {"scanId": str(scan_id)})
                if str(status.get("status", "100")) >= "100":
                    break
                time.sleep(2)
        except Exception:
            return

    def _wait_passive(self, client: httpx.Client, zap_url: str, zap_key: str, ctx, max_seconds: int = 120) -> None:
        deadline = time.time() + max(10, max_seconds)
        while time.time() < deadline:
            ctx.check_cancelled()
            try:
                data = self._zap_get(client, zap_url, zap_key, "pscan/view/recordsToScan/")
                remaining = int(data.get("recordsToScan", 0))
                if remaining <= 0:
                    return
            except Exception:
                return
            time.sleep(2)

    def _run_active_scan(self, client: httpx.Client, zap_url: str, zap_key: str, target: str, ctx, max_seconds: int = 180) -> None:
        try:
            data = self._zap_get(client, zap_url, zap_key, "ascan/action/scan/", {"url": target, "recurse": "false"})
            scan_id = data.get("scan")
            if scan_id is None:
                return
            deadline = time.time() + max(30, max_seconds)
            while time.time() < deadline:
                ctx.check_cancelled()
                status = self._zap_get(client, zap_url, zap_key, "ascan/view/status/", {"scanId": str(scan_id)})
                if str(status.get("status", "100")) >= "100":
                    break
                time.sleep(3)
        except Exception:
            return

    def _add_replacer_rule(self, client: httpx.Client, zap_url: str, zap_key: str, header_name: str, header_value: str) -> str | None:
        # Best-effort: make ZAP add the auth header to requests (spider/active/passive-originated).
        try:
            params = {
                "description": f"sectest-auth-{header_name.lower()}",
                "enabled": "true",
                "matchType": "REQ_HEADER",
                "matchRegex": "false",
                "matchString": header_name,
                "replacement": header_value,
                "initiators": "",
            }
            data = self._zap_get(client, zap_url, zap_key, "replacer/action/addRule/", params)
            # ZAP may not return an id; use description as removable identifier fallback.
            return str(data.get("id") or params["description"])
        except Exception:
            return None

    def _remove_replacer_rule(self, client: httpx.Client, zap_url: str, zap_key: str, rule_id: str) -> None:
        try:
            # try by id first, then by description
            try:
                self._zap_get(client, zap_url, zap_key, "replacer/action/removeRule/", {"id": rule_id})
                return
            except Exception:
                pass
            self._zap_get(client, zap_url, zap_key, "replacer/action/removeRule/", {"description": rule_id})
        except Exception:
            return

    def _send_request_with_headers(self, client: httpx.Client, zap_url: str, zap_key: str, method: str, url: str, headers: dict[str, str]) -> bool:
        if not headers:
            return False
        header_lines = "".join([f"{k}: {v}\r\n" for k, v in headers.items()])
        req = f"{method.upper()} {url} HTTP/1.1\r\nHost: {httpx.URL(url).host}\r\n{header_lines}\r\n"
        # Try common ZAP endpoint names across versions.
        for path, params in [
            ("core/action/sendRequest/", {"request": req, "followRedirects": "true"}),
            ("core/action/sendHarRequest/", {"request": req, "followRedirects": "true"}),
        ]:
            try:
                self._zap_get(client, zap_url, zap_key, path, params)
                return True
            except Exception:
                continue
        # Final fallback: direct request through ZAP proxy so passive scan can see it.
        try:
            proxies = {"http": zap_url, "https": zap_url}
            with httpx.Client(proxies=proxies, verify=False, follow_redirects=True, timeout=20.0, trust_env=False) as proxied:
                proxied.request(method.upper(), url, headers=headers)
            return True
        except Exception:
            return False

    def _get_alerts(self, client: httpx.Client, zap_url: str, zap_key: str, target: str) -> list[dict[str, Any]]:
        try:
            data = self._zap_get(client, zap_url, zap_key, "core/view/alerts/", {"baseurl": target, "start": "0", "count": "100"})
            alerts = data.get("alerts", [])
            if isinstance(alerts, list):
                return alerts
        except Exception:
            pass
        return []

    def _build_outcome(self, ctx, alerts: list[dict[str, Any]], started, is_active: bool) -> ModuleOutcome:
        finished = utc_now()
        scan_label = "OWASP ZAP Active Scan" if is_active else "OWASP ZAP Passive Scan"

        if not alerts:
            return ModuleOutcome(
                status=Status.PASSED,
                classification=FindingClassification.INFORMATIONAL,
                severity=Severity.INFORMATIONAL,
                summary=f"{scan_label} completed with no alerts for the scanned target.",
                evidence=[],
            )

        extra_results: list[Result] = []
        evidence = []
        highest = Severity.INFORMATIONAL
        sev_order = [Severity.INFORMATIONAL, Severity.LOW, Severity.MEDIUM, Severity.HIGH, Severity.CRITICAL]

        for idx, alert in enumerate(alerts[:50]):
            risk_raw = alert.get("riskcode", alert.get("risk", "0"))
            risk = str(risk_raw).strip().lower()
            confidence = str(alert.get("confidence", "1")).strip().lower()
            severity = ZAP_RISK_TO_SEVERITY.get(risk, Severity.INFORMATIONAL)
            classification = ZAP_CONFIDENCE_TO_CLASSIFICATION.get(confidence, FindingClassification.POTENTIAL)
            if sev_order.index(severity) > sev_order.index(highest):
                highest = severity

            plugin_id = str(alert.get("pluginId", alert.get("pluginid", idx)))
            name = str(alert.get("name", alert.get("alert", "ZAP Alert")))[:200]
            desc = str(alert.get("description", ""))[:4000]
            solution = str(alert.get("solution", ""))[:4000]
            reference = str(alert.get("reference", ""))[:2000]
            instance = (alert.get("instances") or [{}])
            instance0 = instance[0] if isinstance(instance, list) and instance else {}
            uri = str(alert.get("url", instance0.get("uri", ctx.api.url)))[:2000]

            alert_evidence = Evidence(
                type="zap_alert",
                request_redacted={"method": instance0.get("method", ctx.api.method), "url": uri},
                response_redacted={"evidence": str(alert.get("evidence", ""))[:1000]},
                assertions=[{"name": name, "pluginId": plugin_id, "risk": alert.get("risk"), "confidence": alert.get("confidence")}],
                metadata={"reference": reference[:1000], "cweid": alert.get("cweid"), "wascid": alert.get("wascid")},
            )
            evidence.append(alert_evidence)

            extra_results.append(Result(
                assessment_run_id=ctx.job.assessment_run_id,
                assessment_result_id=ctx.job.assessment_result_id,
                assessment_api_item_id=ctx.job.assessment_api_item_id,
                status=Status.FAILED if severity in {Severity.LOW, Severity.MEDIUM, Severity.HIGH, Severity.CRITICAL} else Status.PASSED,
                finding_classification=classification if severity != Severity.INFORMATIONAL else FindingClassification.INFORMATIONAL,
                severity=severity,
                summary=f"{name} detected by {scan_label}.",
                impact=desc[:1000],
                recommendation=solution[:1000],
                evidence=[alert_evidence],
                started_at=started,
                finished_at=finished,
                requests_sent=0,
                test_key=f"zap.alert.{plugin_id}",
                test_name=f"ZAP: {name}",
                test_description=desc[:500],
                owasp_refs=[f"ZAP-{plugin_id}"],
                reason=f"ZAP plugin {plugin_id} reported {alert.get('risk', 'Unknown')} risk.",
            ))

        summary = f"{scan_label} completed with {len(alerts)} alert(s). Highest severity: {highest.value}."
        return ModuleOutcome(
            status=Status.FAILED if highest in {Severity.LOW, Severity.MEDIUM, Severity.HIGH, Severity.CRITICAL} else Status.PASSED,
            classification=FindingClassification.POTENTIAL if highest != Severity.INFORMATIONAL else FindingClassification.INFORMATIONAL,
            severity=highest if highest != Severity.INFORMATIONAL else Severity.INFORMATIONAL,
            summary=summary,
            impact="ZAP identified potential security issues. Review each alert and validate before remediation.",
            recommendation="Review ZAP alerts, validate true positives, and remediate confirmed issues.",
            evidence=evidence[:10],
            extra_results=extra_results,
        )
