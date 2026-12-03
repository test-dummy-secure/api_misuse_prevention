# Gateway Integration Design

## Purpose

This document defines how the platform connects to API gateways, discovers gateway-managed APIs, and normalizes provider data into the platform's canonical model. **Gateway management/control-plane interfaces are the only discovery source in v1.**

## Current implementation (baseline)

- Implemented adapter: `backend/app/Services/Gateway/ApisixAdapter.php` implementing `GatewayAdapterInterface`.
- Read-only APISIX Admin API access using `X-API-KEY`.
- Connection test, paginated resource fetch (`routes`, `services`, `upstreams`), normalization, checksum.
- Laravel stores encrypted credentials in `gateway_connections.credentials` and exposes only `key_hint`.
- Discovery orchestration: `DiscoveryService` + `SyncGatewayConnection` queued job + `DiscoverySyncRun`.
- Verified locally against APISIX 3.21.0/crAPI stack: test connection OK (after page_size fix), sync completed.

## Design principles

- **Gateway-only discovery**: No repo/source scanning, frontend code analysis, runtime traffic/log ingestion, or independent Swagger/OpenAPI discovery. Gateway-exposed specs/metadata may be stored as gateway metadata only.
- **Adapter isolation**: Provider-specific logic lives only in adapters.
- **Capability-driven behavior**: UI/discovery/planning adapt to declared capabilities; unsupported features become explicit issues, not assumptions.
- **Read-only by default**: Use least-privilege/read-only management credentials.
- **Auditable and resumable**: Every sync has a run record, status, stats, warnings, errors, timestamps.
- **Idempotent normalization**: Repeated syncs upsert by stable gateway identity and checksum.

## Adapter contract

```php
interface GatewayAdapterInterface
{
    public function testConnection(GatewayConnection $connection): array;
    public function fetchResources(GatewayConnection $connection, string $resourceType): array;
    public function normalize(array $resource, string $resourceType): array;
}
```

### Target contract (Phase C evolution)

```text
supports(type): bool
capabilities(connection): CapabilitySet
validateConfig(config): ValidationResult
testConnection(connection): ConnectionResult
discover(connection, cursor): DiscoveryPage<NormalizedResource, DiscoveryIssue>
normalize(resource, context): CanonicalResource
```

`CapabilitySet` fields:
- `resources`: routes/services/upstreams/products/apps/policies/plugins/stages/workspaces
- `pagination`: page/cursor/none
- `change_tracking`: etag/revision/timestamp/none
- `auth`: api_key/basic/oauth2/client_cert/iam/azure_ad/gcp_sa/custom
- `metadata`: methods/path/host/upstream/auth/rate_limit/plugins/spec_ref/descriptions/version
- `environments`: native stages/workspaces/environments supported
- `permissions_model`: read-only scope names/known limitations

## Canonical normalization model

| Canonical entity | Purpose | Key fields |
|---|---|---|
| `GatewayConnection` | Configured management endpoint | project, environment, type, management_url, auth_type, encrypted credentials, status, settings, last_sync_at/error |
| `GatewayResource` | Raw normalized gateway object | connection, resource_type, external_id, payload, checksum, first/last_seen_at, removed_at |
| `DiscoveredApi` | Canonical API inventory record | project/environment/connection/resource refs, external_route_id, name/path/methods/service/upstream/plugins/labels/hosts/description, exposure, status, checksum, discovery timestamps, removed flags |
| `DiscoverySyncRun` | Sync execution history | connection, triggered_by, status, started/completed_at, stats, error/warnings |
| `DiscoveryIssue` (planned) | Structured discovery problem | sync_run, severity, code, resource_type, external_id, message, retryable, raw_ref |

## All-gateway capability matrix (design target)

| Gateway type | Examples | Mgmt/control-plane source | Expected auth | Discoverable resources | Normalization notes | Status |
|---|---|---|---|---|---|---|
| Self-hosted admin API | Apache APISIX | Admin API `/apisix/admin/*` | API key | routes, services, upstreams, plugins, consumers | Route is primary API record; service/upstream enrich | **Implemented (v1)** |
| Enterprise/self-hosted APIM | Kong OSS/Enterprise/Konnect | Admin API / Konnect API | API key/RBAC token | services, routes, plugins, consumers, workspaces | Workspace/service/route hierarchy; plugin policies | Planned |
| Cloud API management | AWS API Gateway (REST/HTTP) | AWS APIs/SDK | IAM/SigV4 | APIs, stages, routes, integrations, authorizers | Stage maps to environment; operations/routes normalized | Planned |
| Cloud API management | Azure API Management | Azure ARM/APIM APIs | Azure AD/service principal | APIs, operations, products, policies, revisions | Policy XML parsed for metadata only; revisions/versioned APIs | Planned |
| Cloud API management | Google Apigee/Apigee X | Apigee APIs | OAuth2/service account | API proxies/products/environments/revisions | Proxy endpoint flows normalized cautiously; metadata may be partial | Planned |
| Self-hosted gateway | NGINX (Plus/ACM), Tyk, Gravitee, WSO2, 3scale | Product management API | token/basic/OAuth2 | APIs/routes/policies/apps/upstreams | Capability flags per product/version; some metadata unavailable | Planned |
| K8s/control plane | Kubernetes Gateway API, Istio, Envoy Gateway, Gloo | Kubernetes API/control plane | kubeconfig/service account/RBAC | GatewayClass/Gateway/HTTPRoute/services | Control-plane only; do not scan app code/manifests from repos | Planned |
| Edge/CDN API gateway | Cloudflare, Akamai | Vendor management APIs | API token/OAuth2 | zones/routes/rules/api endpoints/policies | Vendor-specific resources normalized into operations; rate limits apply | Planned |
| Generic/custom | Vendor-specific management API | Customer-provided HTTP API | configurable | mapped by profile | Only with explicit mapping/profile and fixtures; never guessed | Planned (profile-based) |

## Discovery flow

```mermaid
flowchart TD
    A[User triggers sync / schedule] --> B[Create DiscoverySyncRun pending]
    B --> C[Queue SyncGatewayConnection job]
    C --> D[DiscoveryService.executeSync]
    D --> E[Resolve adapter by gateway type]
    E --> F[Fetch resources by capability]
    F --> G[Normalize + checksum]
    G --> H[Upsert GatewayResource]
    H --> I[Upsert DiscoveredApi]
    I --> J[Apply auto category suggestions]
    J --> K[Mark missing resources/APIs removed]
    K --> L[Update sync run stats/warnings/status]
    L --> M[Audit log + connection status]
```

## Error handling and partial discovery

- Connection/auth/response errors become `GatewayException` subclasses; message is redacted before persistence/audit.
- Optional resource types (services/upstreams) may fail while routes succeed: sync becomes `completed_with_warnings`.
- Missing required route normalization fails the run.
- Unsupported resource types/capabilities must be recorded as discovery issues (planned explicit table).
- Pagination is bounded (`maxPages` guard) and should emit warning when truncated.

## Security controls

- Credentials encrypted at rest via Laravel encrypted cast; never exposed in API responses.
- Read-only/viewer key used for discovery where possible.
- Redact secrets in logs/errors/audit.
- Validate management URL scheme/host as configured; SSRF protections should be added for non-local deployments.
- Internal worker endpoints protected by `internal.worker` token middleware.

## Gaps / next work

1. Adapter registry/factory and capability interface.
2. `DiscoveryIssue` persistence and UI.
3. Per-provider config schemas and auth types (OAuth2/IAM/Azure AD/certs).
4. Cursor/change-tracking support and incremental sync.
5. Gateway resource-level evidence retention policy.
6. Manual project mapping workflow for uncertain APIs.
7. Rate-limit/backoff and per-connection sync locks for large gateways.
