# Security Testing Design

Assessment jobs are created by Laravel and consumed by the Python worker from Redis. The worker uses Pydantic contracts, allowlist validation, environment approval, explicit approval, rate limits, timeouts, request budgets, cancellation checks, and redaction.

Current worker policy is deliberately narrow: only GET, HEAD and OPTIONS are allowed. Non-read-only methods are blocked. Plain HTTP is blocked unless the assessment explicitly enables it, which is intended only for the isolated local target. Raw credentials must be referenced through secret references, not embedded in jobs.

Not every seeded test definition has an implemented worker module. Unsupported checks return `Not Tested`, not a pass. Evidence is redacted before publishing and before Laravel persistence. This worker is not a general-purpose scanner and must not be pointed at targets outside the approved assessment scope.
