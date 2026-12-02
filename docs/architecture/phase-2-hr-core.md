# Phase 2 — HR Core Architecture

## Context

Phase 1 provides UUID tenants, owner/member memberships, a request-scoped `TenantContext`, verified Sanctum authentication, and API versioning at `/api/v1`. It does not provide authorization policies or a permission catalog. Phase 2 extends the existing modular monolith; it does not create another tenant entity or alter the authentication contract.

## Request and authorization flow

```mermaid
flowchart LR
    C[Flutter/API client] --> A[Sanctum authentication]
    A --> V[Verified email middleware]
    V --> T[X-Tenant-ID membership resolution]
    T --> O[Tenant owner authorization]
    O --> R[Form Request validation]
    R --> S[Domain service and transaction]
    S --> M[Eloquent model and tenant-aware constraints]
    M --> P[API Resource]
```

Every Phase 2 route requires `auth:sanctum`, `verified`, the existing `tenant` middleware, and tenant-owner authorization. Tenant context is selected from `X-Tenant-ID` and proven through authenticated membership. The owner check uses the membership role in the resolved context. No client-supplied tenant ID is accepted in a body.

The owner-only policy intentionally covers read access as well as writes because Phase 1 defines no HR permissions and employee resources include personal data. Member read access waits for an approved permission model. The only recognized role values remain Phase 1's `owner` and `member`.

Deployment, migration, private storage, cache, proxy, backup, and recovery controls are documented in the [Phase 2 HR Core deployment runbook](../development/phase-2-hr-core-deployment.md).

## Module boundaries

- **Organization:** one-to-one company profile, departments, positions, work locations.
- **Employee:** employee records, private photo, append-only change events.
- **Assignment:** effective-dated department/position/manager/location history.
- **Employment:** effective-dated employment contract records, with no pay data.
- **Documents:** metadata and private file lifecycle, scoped through employee and tenant.
- **Import:** synchronous CSV parsing/row validation followed by a single transaction.

Controllers remain thin. Form Requests validate client data, domain services enforce tenant relationships and lifecycle invariants, models/migrations enforce referential integrity, and API Resources expose explicit allowlists.

## Important invariants

- Every HR-owned table stores `tenant_id`; business IDs are UUIDs.
- Composite `(tenant_id, id)` foreign keys constrain each relationship to the same tenant.
- The company's display name remains `tenants.name`; `company_profiles` contains additional HR/legal/contact data.
- Department, position, location, employee, contract, assignment, and document reads are scoped through the current `TenantContext`.
- No HR endpoint automatically provisions, deletes, or revokes authentication accounts/tokens.
- Assignment and contract history is append-preserving. Overlaps, self-reporting, and manager cycles are rejected.
- No hard-delete API is provided for organization, employee, contract, assignment, or document history.
- File bytes live on a private disk. API responses contain document metadata only, never raw filesystem paths or public URLs.
- CSV import is validated in full and then written atomically. Invalid input is not partially imported.

## Rate limiting

Phase 2 management API requests use a client-IP keyed limit of 120 requests/minute. Private file uploads, employee photos, company logo uploads, and CSV import additionally use a 10-per-minute IP limit. Laravel's throttle middleware runs before authentication and tenant resolution, so it cannot safely derive tenant/user keys; a trusted proxy and shared cache must be configured for multi-instance deployment.

## Storage and transaction boundaries

Database mutations involving multiple related rows use a transaction. Upload bytes and SQL cannot share a transaction: the application writes a randomized file to the private disk, writes metadata in a DB transaction, removes the new file if the DB operation fails, and only then removes any replaced file. File deletion/cleanup failures are surfaced and logged; no public fallback is used.

## Future compatibility (not implemented)

The effective-dated assignment model provides a stable source for later scheduling/attendance; contract history provides employment context for future leave/payroll. No shift, attendance, approval, leave, overtime, payroll, salary, or payslip schema is included in Phase 2.
