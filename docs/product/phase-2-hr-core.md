# ORVANTA Phase 2 — HR Core Product Requirements

Status: implementation baseline for the Phase 2 HR Core API. This document describes the Phase 2 scope only; attendance, scheduling, leave, approval, payroll, web dashboards, and Flutter UI remain out of scope.

## Objective

Establish the tenant-scoped organization and employee source of truth consumed by future operational modules. All management access is through the versioned `/api/v1` API.

## Modules

1. Company profile attached one-to-one to the existing tenant.
2. Departments with optional self-referencing parent hierarchy.
3. Positions with optional department association.
4. Work locations with validated coordinates and geofence radius.
5. Employee records, independent from authentication accounts.
6. Effective-dated employee assignments for department, position, manager, and work location.
7. Historical employment contracts without payroll/compensation fields.
8. Private employee documents and private employee/company logo files.
9. Atomic synchronous CSV employee import with line-level validation results.

## Business decisions for unspecified rules

- The existing `tenants` row remains the tenant identity. Company profile details live in a one-to-one `company_profiles` record. `tenants.name` remains the canonical company display name and is exposed as `company_name`; updates keep the display name and profile changes in one transaction.
- Phase 1 currently has only `owner` and `member` membership roles and no permission system. Until that is expanded, **only tenant owners may read or mutate Phase 2 HR Core data**. No new role, invitation flow, or permission module is introduced.
- Employee records do not automatically create/login-link a `users` account. Phase 2 has no employee invitation/provisioning API.
- Employee lifecycle statuses: `active`, `inactive`, `suspended`, `resigned`, `terminated`. `resigned` and `terminated` are terminal. Employee status does not revoke tokens or modify accounts and does not automatically alter contract records.
- Contract types: `permanent`, `fixed_term`, `probation`, `internship`, `freelance`; contract statuses: `active`, `completed`, `terminated`. Employment history is retained; there is no delete endpoint.
- An employee cannot have overlapping contract date ranges. Permanent contracts may have no end date; a later contract requires closing the earlier range first.
- Assignment history is effective-dated and non-overlapping. A transfer closes the current open assignment the day before the new effective date and inserts a new immutable assignment. A self-manager or reporting cycle is rejected.
- Department, position, and location records are deactivated, not hard-deleted. Department hierarchy and employee references must remain resolvable for historical records.
- Employee profile changes are recorded as append-only change events. The event records changed field names, actor, and timestamp, not old/new personal data values.
- Employee import is synchronous, limited to 500 rows and a 5 MiB CSV. It is **atomic**: all rows and relationships are validated before writes; any invalid row yields `422` with line errors and inserts no employees. Valid imports commit in one transaction.
- Private file uploads are limited to 10 MiB for employee documents and 5 MiB for images, and validated by server-inspected content/type. Employee documents support PDF/JPEG/PNG/WebP/DOC/DOCX; profile photos and company logos support JPEG/PNG/WebP. Files are stored on Laravel's non-public local disk, never served through a public URL, and only owner-authorized download endpoints return file responses.
- Supported list filtering and sorting are allowlisted; pagination size is bounded to 100. No arbitrary SQL sort column is accepted.
- Code and employee-number uniqueness is tenant-scoped and continues to reserve codes for soft-deleted/archived records.

## Acceptance criteria

- Tenant owners can manage the company profile, departments, positions, locations, employees, assignments, contracts, and documents through API v1.
- Non-owner members, unverified accounts, unauthenticated callers, and users selecting another tenant cannot read or mutate HR data.
- Composite foreign keys and application validation prevent cross-tenant references.
- Employee assignment and contract history survives transfer/status updates and is not destructively overwritten.
- Document contents and storage paths never appear in JSON, and downloads require authorization.
- Import template and all-or-nothing CSV import are documented and testable.
- The Phase 1 contract remains unchanged; no Phase 3 or later feature is implemented.
