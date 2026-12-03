# API Security Assessment — Frontend

Vue 3 single-page application for an API security assessment platform. The UI is
backed exclusively by the Laravel API contract documented below; it contains no
seeded statistics, dummy APIs or fabricated findings.

> **Verification status: unexecuted runtime.** The frontend was assembled without
> a running backend, Docker daemon, APISIX instance or browser-based integration
> test. Local dependency installation and a production bundle compile were used
> only as authoring checks. They are not a substitute for end-to-end runtime
> verification against the backend. Treat all API field mappings as needing
> confirmation against the deployed Laravel resources.

## Stack

- Vue 3 (Composition API, `<script setup>`)
- Vite 6
- Vue Router 4
- Pinia 2
- PrimeVue 4 (Aura theme) + PrimeIcons
- Tailwind CSS 3
- Axios

## Getting started

```bash
cd frontend
npm ci
npm run dev
```

The dev server listens on `0.0.0.0:5173`. `/api` is proxied to
`http://backend:8000`, matching the Docker Compose service name. Running Vite
directly on the host therefore requires a resolvable `backend` hostname, or a
temporary change to the proxy target in `vite.config.js`.

Production bundle (compile only, not a deployment recipe):

```bash
npm run build
npm run preview
```

### Docker

```bash
docker build -t api-security-frontend ./frontend
docker run --rm -p 5173:5173 api-security-frontend
```

The container runs Vite in development mode (`npm run dev -- --host 0.0.0.0`) as
specified for this workspace. For a production deployment, serve the `dist/`
output from a static web server and proxy `/api` to the backend instead.

## API contract used

Base URL: `/api` through the Vite proxy.

| Area | Requests |
|---|---|
| Auth | `POST /auth/register`, `POST /auth/login`, `POST /auth/logout`, `GET /auth/me` |
| Projects | `GET/POST /projects`, `GET/PUT/DELETE /projects/{id}` |
| Environments | `GET/POST /projects/{project}/environments`, `GET/PUT/DELETE /environments/{id}` |
| Gateway connections | `GET/POST /gateway-connections`, `GET/PUT/DELETE /gateway-connections/{id}`, `POST /gateway-connections/{id}/test`, `POST /gateway-connections/{id}/sync`, `GET /gateway-connections/{id}/sync-runs` |
| Discovered APIs | `GET /discovered-apis?project_id=&environment_id=&gateway_connection_id=&status=&search=&page=` (Laravel paginated `{data, links, meta}`) |
| Dashboard | `GET /dashboard/summary` |

`POST /gateway-connections/{id}/sync` responses are rendered with the returned
`status` and `sync_run_id`. No sync result is inferred from a connection ID.

## Screens

- **Sign in / Register** — email/password authentication with server error
  messages, validation and redirect back to the requested route.
- **App shell** — responsive sidebar, route titles, user identity, sign out and
  a persisted light/dark theme toggle.
- **Dashboard** — `/dashboard/summary` metric cards, zero/empty workspace state,
  and the latest activity table from the API. No local sample rows.
- **Projects** — project list and creation dialog, deletion with confirmation,
  per-project environment list and environment creation. Active-testing consent
  is captured with the environment form.
- **Gateway Connections** — APISIX connection list and creation form (project,
  environment, management URL, API-key auth), test action, discovery sync with
  inline status/sync-run ID, sync history dialog, last-sync timestamp and
  deletion with confirmation.
- **Discovered APIs** — server-side filters (project, environment, gateway
  connection, discovery status, search), paginated inventory table, auth and
  rate-limit indicators derived from returned plugin metadata, discovery
  timestamps, and a detail drawer with categories, applicable test profile,
  plugins, upstream and raw gateway configuration summary when returned by the
  API.

## Security and session behavior

- The bearer token and user are stored in `localStorage` and attached by an axios
  request interceptor as `Authorization: Bearer <token>`.
- A `401` response clears the stored session and redirects to `/login` (guarding
  against redirect loops during the initial auth check).
- The gateway API key is only present in the create-connection form. It is never
  requested back, rendered in tables, or persisted in a Pinia store. The backend
  is responsible for encrypting it and redacting secrets from gateway payloads.
- As defense in depth, gateway URLs are displayed without userinfo/sensitive
  query parameters, and raw gateway/plugin/upstream JSON is recursively redacted
  for sensitive-looking keys before rendering.
- No gateway secrets, tokens, request bodies or evidence are logged by the
  frontend.

## Known limitations / assumptions

1. **Runtime unverified.** No backend, database, APISIX stack or Docker daemon
   was available. Login, discovery, gateway test/sync and screen behavior have
   not been exercised end-to-end.
2. **Backend response shape assumptions.** List endpoints are treated as either
   a bare array or Laravel's `{data: []}` envelope. Projects, environments and
   gateway connections are assumed to be unpaginated; only discovered APIs use
   pagination metadata.
3. **Discovered API detail source.** The contract has no
   `GET /discovered-apis/{id}` endpoint, so the drawer renders the row returned
   by the list request. If the list omits raw gateway config, categories or test
   profiles, the drawer shows an explicit empty state rather than fetching an
   undocumented endpoint.
4. **Adaptive field aliases.** Gateway/project names, methods, plugin keys,
   categories and test profiles are read from common snake_case aliases
   (`methods_json`/`methods`, `plugins_json`/`plugins`, `external_route_id`/
   `external_id`, etc.). The actual Laravel resources must be aligned with these
   names or updated in the views.
5. **Status filter.** Known discovery status values from the design docs are
   offered, and the select is editable so a backend-specific status value can be
   typed. It is not populated from a status enum endpoint (none is in the
   contract).
6. **Gateway support.** Only `type=apisix` and `auth_type=api_key`
   (`X-API-KEY`) are offered, matching the documented APISIX integration.
7. **No edit UI.** Update services for projects, environments and gateway
   connections exist, but the requested screens only need list/create/delete and
   test/sync. Secrets are intentionally never pre-filled for editing.
8. **No client-side authorization model.** Navigation is not role-filtered; the
   backend must enforce permissions on every request.
9. **No background polling.** A sync is not polled to completion; use the sync
   history refresh action to retrieve subsequent run states.
10. **Tailwind/PrimeVue pinned.** Versions are pinned in `package.json` and
    `package-lock.json` for reproducible `npm ci` installs. `@primevue/themes`
    is used by PrimeVue 4.2; its npm deprecation notice points to
    `@primeuix/themes`, which should be evaluated with a PrimeVue upgrade.
11. **Token storage.** The bearer token is kept in `localStorage` as required,
    which is readable by any successful XSS. Use HTTPS, a strict CSP and
    short-lived/revocable tokens in deployment.

## Source map

```text
frontend/
├── Dockerfile
├── index.html
├── package.json / package-lock.json
├── postcss.config.js / tailwind.config.js
├── vite.config.js
└── src/
    ├── App.vue
    ├── main.js
    ├── style.css
    ├── components/AppShell.vue
    ├── router/index.js
    ├── services/        # axios client + one module per API area
    ├── stores/          # Pinia instance and auth store
    └── views/           # Login, Register, Dashboard, Projects,
                         # GatewayConnections, DiscoveredApis
```
