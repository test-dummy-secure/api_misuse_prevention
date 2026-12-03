# API Classification Design

## Purpose

Define how discovered APIs are categorized for inventory filtering, test planning, and reporting. Classification is **advisory metadata** - it informs planning but does not prove security posture.

## Current implementation

- Categories stored in `api_categories` (seeded by `ApiCategorySeeder`).
- Many-to-many mappings in `api_category_mappings` with `confidence`, `reasoning`, `source` (`auto`/`manual`), `assigned_by`.
- `CategorySuggester` derives suggestions from gateway metadata only: path segments, methods, name/service/description, labels, plugins.
- `DiscoveryService.applyCategorySuggestions()` updates auto mappings on new/changed APIs; manual mappings are preserved.
- Manual review endpoint: `POST /api/discovered-apis/{api}/review` can set exposure, notes, and category slugs.
- Frontend inventory supports review/filtering.

## Classification rules

- **Gateway metadata only**. No source code, traffic, or independent spec crawling.
- **Multi-category allowed**. An API can have several categories.
- **Confidence and reasoning required** for auto suggestions.
- **Manual override wins**. Auto resync must not overwrite manual assignments.
- **Unknown is acceptable**. Low confidence/ambiguous APIs should be marked `unknown` or left for review.

## Current category set

Seeded categories include: Authentication, User Management, Admin, Payment, Order Management, Product Management, Inventory, Customer Management, File Management, Data Management, Reporting, Public APIs, Unknown/Other (as configured by seeder). Categories must remain configurable/extensible.

## Suggestion flow

```mermaid
flowchart LR
    A[DiscoveredApi normalized] --> B[CategorySuggester]
    B --> C[Signals: path/method/plugins/labels/name/desc]
    C --> D[Candidate categories + confidence + reason]
    D --> E{Manual mapping exists?}
    E -->|Yes| F[Keep manual mappings]
    E -->|No| G[Upsert auto api_category_mappings]
    G --> H[Remove stale auto mappings]
```

## Signal model (current)

| Signal | Example | Confidence behavior |
|---|---|---|
| Path segment keywords | `/login`, `/admin`, `/payments` | High/medium depending on specificity |
| Gateway auth plugins | `key-auth`, `jwt-auth`, `oauth` | High for Authentication |
| Labels/visibility | `visibility=public` | Low/medium for Public API |
| Method | `GET/POST/PUT/DELETE` | Supporting signal only |
| Name/service/description | "billing", "catalog" | Supporting signal |

## Data model

`api_categories`
- `id`, `name`, `slug`, `description`, `color`, `icon`, timestamps.

`api_category_mappings`
- `discovered_api_id`, `api_category_id`, `confidence` (0-100), `reasoning`, `source` (`auto`/`manual`), `assigned_by`, timestamps.
- Unique mapping per API/category.

## API behavior

- `GET /api/discovered-apis` includes categories.
- `POST /api/discovered-apis/{api}/review` accepts `exposure`, `notes`, `category_slugs`.
- Category CRUD/admin API is **not yet implemented**; categories are seeded.

## Test planning integration

`AssessmentOrchestrator` selects `SecurityTestDefinition`s by:
- explicit `test_keys` if provided;
- active definition;
- method applicability;
- API category mapping slug matches definition category, or definition category is configuration/authorization fallback.

This means classification quality directly affects assessment coverage; therefore low-confidence suggestions must be reviewable.

## Gaps / next work

1. Category management API/UI (create/rename/disable/color/icon/description).
2. Configurable rule engine or weighted classifier with versioned rules.
3. Persist classifier version and evidence signals for auditability.
4. Bulk review and "uncertain classification" queue.
5. Prevent unsafe auto-classification from driving destructive tests - tests still require scope/approval/mode checks.
6. Add confidence threshold settings per project/org.
7. Unit tests for CategorySuggester and mapping preservation.
