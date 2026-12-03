# APISIX Integration

`backend/app/Services/Gateway/ApisixAdapter.php` uses APISIX Admin API read endpoints for routes, services and upstreams. It sends `X-API-KEY`, applies connect/read timeouts, and requests `page`/`page_size` batches. It accepts APISIX v3 `{total,list}`, legacy `{node:{nodes}}`, and plain-list response shapes.

The backend uses only the viewer key. The admin key is reserved for local route provisioning. The adapter does not mutate gateway configuration.

The bootstrap scripts register local crAPI routes with stable IDs. Verify gateway health and Admin API results before creating a gateway connection in the UI. APISIX behavior still requires live verification against the image tag in Compose.
