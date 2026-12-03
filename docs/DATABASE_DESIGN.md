# Database Design

MySQL is the system of record. Foreign keys and unique constraints are defined in `backend/database/migrations`.

## Core relationships

- A user owns projects; projects contain environments and gateway connections.
- Gateway connections own gateway resources, discovery sync runs and discovered APIs.
- Discovered APIs connect to categories through `api_category_mappings`; automatic suggestions and manual assignments are distinguished by `source`.
- Assessment runs contain API items; items contain test results.
- Results can own findings and redacted evidence. Findings also reference the discovered API for inventory-level filtering.
- Project reports reference their project and optionally an assessment run.
- Audit logs record user and system activity without raw gateway credentials.

Historical discovered APIs are retained when a route disappears. Their status and removal timestamps are updated instead of deleting the inventory record. Assessment results remain linked to the original API item.
