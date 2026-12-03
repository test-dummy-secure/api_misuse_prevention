# Architecture

## Data flow

1. Vue calls the authenticated Laravel API.
2. Laravel stores projects, environments and encrypted APISIX credentials in MySQL.
3. A queue job reads APISIX routes, services and upstreams using the configured read-only key.
4. Laravel normalizes route records, retains removed routes and writes category suggestions.
5. An explicitly approved assessment creates bounded Redis jobs.
6. The Python worker checks job scope before sending read-only HTTP requests and redacts evidence.
7. Worker results are ingested by Laravel and persisted with assessment results, findings and evidence.
8. Project reports export recorded inventory, assessment coverage and findings.

## Trust boundaries

- All published development ports bind to loopback.
- APISIX Admin credentials remain in provisioning configuration; Laravel receives the viewer key only.
- Gateway credentials use Laravel encrypted casts and are excluded from API resources.
- Worker jobs require explicit approval, an environment allowlist, a target host allowlist, request budgets and read-only methods.
- OWASP crAPI is intentionally vulnerable and must remain local and isolated.

See [Security Testing Design](SECURITY_TESTING_DESIGN.md) for assessment constraints.
