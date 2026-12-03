# crAPI signing keys

`jwks.json` was fetched on 2026-12-03 from the official OWASP crAPI repository:

```text
https://raw.githubusercontent.com/OWASP/crAPI/main/deploy/docker/keys/jwks.json
```

It is mounted into `crapi-identity` at `/app/keys` by
`infra/docker-compose.yml`, matching the upstream compose (`./keys:/app/keys`).

Important:

- This is the upstream **public test fixture**, which includes private RSA
  material by design so the local crAPI stack can sign tokens.
- It must never be used outside this isolated local target environment.
- Do not regenerate or substitute a different key unless you also update the
  crAPI images/configuration that depend on it.
- The file is intentionally committed; it is not a platform credential.
