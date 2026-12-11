"""Base types for security test modules.

Modules are deliberately small, read-only, and conservative. A module may
only return ``Verified Vulnerability`` when it has concrete HTTP evidence and
the operator supplied an explicit expectation. The runner re-checks that
invariant before publishing results.
"""

from __future__ import annotations

from abc import ABC, abstractmethod
from dataclasses import dataclass, field
from typing import Any

from ..context import TestContext
from ..models import Evidence, FindingClassification, Severity, Status


@dataclass
class ModuleOutcome:
    """The normalized result of one module execution."""

    status: Status
    classification: FindingClassification
    severity: Severity
    summary: str
    impact: str = ""
    recommendation: str = ""
    evidence: list[Evidence] = field(default_factory=list)
    reason: str | None = None
    assertions: list[dict[str, Any]] = field(default_factory=list)
    extra_results: list[Any] = field(default_factory=list)


class SecurityModule(ABC):
    """Contract implemented by every test module."""

    key: str = ""
    category: str = ""
    owasp: str | None = None
    # Metadata-only modules never send a request to the target API. Only these
    # modules may run in the worker's metadata mode (passive assessment).
    metadata_only: bool = False

    def applies(self, ctx: TestContext) -> tuple[bool, str]:
        """Return ``(applicable, reason_if_not)`` for this job."""
        return True, ""

    @abstractmethod
    def run(self, ctx: TestContext) -> ModuleOutcome:
        """Execute the module and return a bounded outcome."""
        raise NotImplementedError
