# Phase 3 — Attendance Architecture

Status: partial. Employee invitation/account linking, Schedule & Shift Management, and the Attendance Engine employee clocking slice are implemented additively. Scheduler-driven terminal states, correction approval, recaps/reports, and mobile clients remain out of scope. Phase 1 and Phase 2 API contracts are unchanged.

## Context and reuse

The implementation must extend the existing Laravel modular monolith and `/api/v1` API. It should reuse:

- Phase 1 Sanctum bearer authentication, verified-email requirement, tenant memberships, `X-Tenant-ID` selection, request-scoped `TenantContext`, and the existing owner role. Add the minimum `employee` membership role without changing owner registration or owner-only HR Core authorization.
- Phase 2 `employees`, `employee_assignments`, `work_locations`, and `company_profiles` as HR sources of truth. Employee and work-location IDs remain UUIDs; assignment rows are effective-dated; work locations contain center coordinates and a geofence radius.
- The private-storage pattern and Laravel's `hr-private` disk, while isolating attendance evidence under a dedicated private directory or separately defined private disk.
- Existing Laravel request → service → model/database → resource separation, transaction boundaries, MySQL/InnoDB constraints, shared cache rate limiting, and database queue/scheduler infrastructure.

No separate tenant model, web dashboard, Flutter code, permission catalog, microservice, or third-party face/GPS provider is proposed.

## Request and identity flow

```mermaid
flowchart LR
    M[Flutter client] --> API[Versioned Attendance API]
    API --> AUTH[Sanctum + verified email]
    AUTH --> TENANT[X-Tenant-ID membership resolution]
    TENANT --> ACCESS{Owner management<br/>or employee self-service?}
    ACCESS -->|Owner| OWNER[Owner authorization]
    ACCESS -->|Self| LINK[Verified employee membership + active link]
    OWNER --> VALIDATE[Form Request validation]
    LINK --> VALIDATE
    VALIDATE --> SERVICE[Attendance domain service]
    SERVICE --> HR[Effective HR Core assignment + active work location]
    SERVICE --> SCHEDULE[Effective schedule + shift occurrence]
    SERVICE --> GEO[Server geofence + capture freshness]
    SERVICE --> FILE[Private selfie storage]
    SERVICE --> DB[(MySQL 8.4 shared schema)]
    JOB[Laravel scheduler / database queue] --> DB
    SERVICE --> RESOURCE[Allowlisted API Resource]
```

### Employee identity boundary

Every active employee must have one individual verified user account. Keep `Employee` and authentication `User` as distinct records. Add tenant-scoped invitation and account-link records; never match or link by email alone. Enforce at most one active link per employee and one active employee link per user in a tenant. Link creation records the verified claimant and happens in the same transaction as membership activation.

The membership role is `employee`, limited to attendance self-service and the employee's own profile/account-link status. It never grants HR Core access. The existing `owner` role and Phase 2 owner-only middleware remain unchanged. Owners cannot be linked for employee self-service attendance in this MVP; invitation acceptance cannot change an owner role.

### Invitation and account onboarding flow

The implemented 72-hour expiry, three-resend/reinvite rolling-24-hour quota, 60-second employee-scoped cooldown, signed capability, existing/new/duplicate-email cases, dedicated transactional outbox, locking, and acceptance workflow are detailed in [Employee invitation and account-link flow](phase-3-employee-invitations.md). Quotas are enforced transactionally per tenant+employee across invitation IDs, owners, and IP addresses; IP/user throttles are supplemental only.

Invite registration/acceptance is a deliberate exception to ordinary tenant resolution: the invitee is not yet a member. Registration is public and capability-scoped only. Acceptance authenticates and verifies the user, validates the capability, and derives a one-operation tenant context from that invitation; it does not trust a client tenant header or grant general access before transaction commit. All other protected endpoints use active membership-based tenant resolution.

Phase 1 `email_outbox` remains verification-only and requires `user_id`. The additive invitation migrations create a dedicated outbox that records invitation ID/version only. Its worker rechecks pending state, version, expiry, active employee, and current email digest before sending. Duplicate email is possible if delivery races cancellation after provider acceptance, but old capabilities are inert and single-use.

Implemented self-service identity reads derive the employee only from the authenticated user, active account status, selected tenant's active `employee` membership, and exactly one active link. No employee ID is accepted. Attendance operations are not registered yet; when implemented they must use the same identity boundary. New attendance requires an active employee; an inactive/resigned employee may clock out an already-open record and read own historical records/photos while account, membership, and link remain active. Owner memberships cannot use employee self-service.

### Account and employee lifecycle

- Deactivation, resignation, termination, or archive blocks clock-in/new attendance and invitation acceptance. An already-open attendance may be clocked out; own history/photos remain readable while account/membership/link remain active. Records and photos remain.
- Membership revocation or link closure blocks subsequent employee API requests immediately. Keep the membership row for historical link FKs but mark it revoked; tenant-context resolution must exclude revoked memberships. It does not delete the user, employee, tokens, or attendance history. A later valid invitation can reactivate a revoked non-owner membership subject to limits.
- Logout/revoking a Sanctum token blocks requests using that token only. It does not unlink the employee or erase attendance.
- A change to the HR Core employee email invalidates pending invitation delivery/acceptance if its digest no longer matches; an owner must issue a new invitation. It never automatically changes the linked user's login email.
- A linked user's login email change must follow Phase 1 verified-email semantics and must not silently relink or invite another account. Require explicit recovery/relinking with audit and verification.
- Reinvitation after cancellation/expiry is a new versioned invitation; after acceptance, recovery/relinking requires an owner-authorized, audited unlink/revoke and new invitation. Enforce no overlapping active links.
- A disabled user account cannot log in, accept invitations, or use any API even with a previously issued token. Retain membership/link/history so authorized reactivation can restore access; reactivation does not override separately revoked membership/link state.
- Employee/user archival preserves historical attendance and link/invitation audit records. Retention/erasure follows a separately approved privacy policy.

## Domain boundaries

- **Configuration:** singleton tenant policy and per-work-location attendance timezone/settings.
- **Scheduling:** tenant-scoped shifts, break intervals, weekly schedule templates, schedule days, and effective-dated employee schedule assignments.
- **Occurrence materialization:** generate a dated attendance record from an effective HR assignment, schedule assignment, shift, location, and policy snapshot.
- **Clocking:** validate an online command, stage its private selfie, lock the scheduled record, evaluate eligibility/geofence/state/idempotency, and commit record and append-only event atomically.
- **Calculation:** pure domain rules calculate late/early outcomes, elapsed work and unpaid-break overlap; all timestamps are server-generated and persisted in UTC.
- **Correction:** append a pending proposed adjustment; do not alter the accepted clock events or run a Phase 4 approval process.
- **History/reporting:** tenant- and employee-scoped queries with bounded pagination; no cross-tenant search or public file link.

Controllers remain thin. Domain services own transaction, locking, schedule resolution, state transitions, and invariant enforcement. MySQL FKs and unique constraints reinforce service validation.

## Implemented Schedule & Shift Management

The additive migration `2026_11_12_123431_create_attendance_schedule_tables.php` adds per-location IANA timezone settings, fixed/flexible shifts and ordered breaks, seven ISO-weekday schedule definitions, and effective-dated employee schedule assignments. Owner-only routes are grouped under the existing verified tenant-owner HR Core middleware. Phase 1/2 migrations and API contracts remain unchanged.

`AttendanceSchedulingService` tenant-scopes reads and writes, validates mutually exclusive fixed/flexible definitions and break intervals, validates all seven schedule days and same-tenant active shifts, and performs assignment replacement inside a transaction. Assignment changes lock the employee row before reading/closing interval history; an earlier open interval is closed the day before the replacement begins, while any other overlap is rejected. Assignment rows are preserved and history reads are paginated.

`ScheduleTimeResolver` accepts only IANA timezone identifiers. It converts local fixed-shift wall times to UTC deterministically: a spring-forward gap advances to the first valid instant and a fall-back fold selects the earlier instant. An overnight shift end is resolved on the next local date. Updating a location timezone changes future resolution only; any later attendance occurrence must snapshot the selected timezone and UTC schedule instants.

`ScheduleResolutionService` accepts an authenticated `User`, not a caller-provided employee ID. It requires the active employee membership and link, active employment, exactly one effective HR Core assignment/location, configured active location timezone, exactly one effective schedule assignment, active schedule, and an active working-day shift. It derives local `work_date` and ISO weekday from the effective location timezone and returns a fixed shift's UTC boundaries or the flexible shift definition. It does not create an attendance occurrence or expose a public route.

The resolver evaluates the local date containing its input instant. It does not look back to a prior-date overnight shift; future clock-out must resolve the already-open occurrence instead. Shift occurrence uniqueness/materialization, clocking, and records are not included in this implementation slice.

## Schedule occurrence materialization and consistency

For MVP, an attendance record is also the identity of its scheduled shift occurrence; there is no employee-facing occurrence-creation resource or separate occurrence row. A tenant scheduler materializes records for a bounded horizon, while clock-in may invoke the same server-side ensure/resolve operation if scheduler lag leaves an otherwise eligible date unmaterialized. That operation derives the occurrence only from the effective HR Core assignment, the employee's effective schedule assignment, that schedule's shift for the work date's local weekday, and tenant policy. No valid active assignment, schedule, or working shift means no occurrence is created and clock-in is rejected.

The server evaluates each candidate work date using the IANA timezone of the effective work location, and sets `work_date` to the local calendar date on which the selected shift starts. A fixed overnight shift ends on the following local date; its occurrence, clock-out, breaks, correction request, and recap identity remain keyed to the start date. A flexible shift's elapsed target may cross midnight without creating another occurrence. Split shifts on one local work date are not supported; neither breaks nor overtime create an occurrence.

The database unique key `(tenant_id, employee_id, work_date)` is authoritative. Both scheduler and clock-in ensure operations lock the tenant-scoped employee row, attempt occurrence materialization in a transaction, and on a unique-key race reload and validate the winner's row instead of inserting another. Clock-in locks that occurrence and changes it from `scheduled` to `clocked_in`. Clock-out resolves the authenticated employee's one open occurrence, regardless of the current local calendar date, and updates that same row to `completed`; the client does not choose the occurrence. An exact idempotency-key/fingerprint retry returns its prior result; a different key against an already-consumed transition receives a conflict.

An occurrence snapshots scheduled UTC start/end, local `work_date`, location timezone and coordinates/radius, shift/break rules, and source assignment/schedule IDs. For multiple work locations with different timezones, the employee's effective HR Core assignment selects the location and timezone used to derive the date; no tenant-wide or device timezone substitutes for it. Schedule and assignment effective dates are evaluated against that local `work_date`. A future unclocked occurrence can be transactionally reconciled to a newly effective assignment/schedule, but retains the same unique identity. Past or clocked records retain their snapshots. Weekly schedules do not include public holidays or date-specific exceptions; recaps are not holiday-aware without a separately approved source.

## Clock command transaction

1. Authenticate, require verified email and active user account; resolve active membership tenant.
2. For self-service, require `employee` role and resolve exactly one active linked employee; lock employee, membership, link, and target occurrence in the canonical order. Owner management/reporting routes use explicit owner authorization.
3. Check idempotency key and payload fingerprint. Return the prior result for an exact retry; reject key reuse with a changed command/payload.
4. For clock-in, derive the candidate local `work_date` and occurrence from the effective HR assignment, schedule assignment, location timezone, and scheduled shift start; atomically ensure/reload the one occurrence allowed by the unique key. For clock-out, find and lock that employee's existing `clocked_in` occurrence, including an overnight occurrence whose `work_date` is yesterday locally. The request supplies neither employee nor occurrence ID.
5. Validate active employee status for clock-in, occurrence/schedule consistency, location/policy, legal state transition, capture freshness, GPS accuracy, and server-calculated geofence result. Clock-out may close an already-open record for an inactive employee only under the locked lifecycle rule.
6. Validate selfie by server-detected image content, extension, size, and image decoding. Strip EXIF/location metadata; store under a random private path outside public web serving.
7. Persist the clock event, server UTC timestamp, validation evidence, photo metadata, calculation updates, and idempotency result atomically.
8. Reconcile the intent after commit or rollback; surface cleanup failures for operational alerting. Never return success if evidence or persistence failed.

The filesystem and database cannot share a transaction. Selfie recovery is explicitly limited to **one host**, with all writers and the scheduler using the same local `hr-private` root and persistent OS lock file. Configure `ATTENDANCE_SELFIE_HOST` to the exact PHP `gethostname()` value on that host; missing or mismatched configuration and non-local disk drivers fail closed. Multi-host, containers with separate filesystems, and network filesystems are unsupported. The hostname check is a deployment guard, not proof against duplicate hostnames or configuration drift; operations must prevent any second host from writing or reconciling.

The writer holds an exclusive lock on `.attendance-selfie.lock` in the private disk root before committing a random tenant-owned cleanup intent, through the complete attendance transaction and immediate reconciliation. It rejects existing outer or raw PDO transactions and requires MySQL autocommit. The attendance transaction locks the intent row before writing; retries reuse the same random path. Reconciliation obtains the same OS lock, locks the intent row in its own transaction and checks committed photo metadata across tenants before deleting. This database lock also waits for an ambiguous server-side commit or rollback after a lost connection. No age-based deletion is used. A failed cleanup stays in the intent table, is logged without a path and retried by `attendance-photos:recover` every minute; the scheduler must be supervised. A surviving committed photo loses only its intent, not its bytes. Locking serializes all attendance selfie writes on this host.

The sanitized image is encoded in memory, not in an application-created staging file. PHP itself receives multipart uploads before application code can create an intent; its upload temporary directory must be private and managed as described in the test/operations notes. This design does not cover files orphaned by the older implementation before the migration.

## Security boundaries

- Never trust tenant or employee IDs from the request body for self-service.
- Scope every record query and relationship by tenant, and protect `(tenant_id, id)` relationships with composite FKs.
- Owner-only setup/report routes and mapped-employee self routes require distinct middleware/policies; do not weaken Phase 2 HR Core middleware.
- Owner role cannot enter `/attendance/me/*`, punch, or access own-photo-as-employee routes. It can view tenant records through owner report routes.
- For an inactive employee, clock-in/new occurrence is rejected; clock-out is allowed only for a pre-existing `clocked_in` occurrence and only if account, membership, link, token, schedule, and closure checks remain valid.
- Membership status and user account status are additive columns with active defaults/backfill. Phase 1 API payloads remain unchanged; all tenant resolution and owner checks require active membership, and login/token authentication rejects disabled users.
- Do not log bearer tokens, raw selfies, raw uploaded bytes, or unnecessary precise location. Keep API resources allowlisted.
- Location and selfie bytes use private storage and authorized download only. Use `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- Rate limit by both source IP and resolved employee for punch/upload operations; shared cache is required across instances.

## Proposed implementation seam

Use an `Attendance` domain namespace alongside existing `HrCore` services, with attendance-specific requests, resources, models, and services. Reuse shared `TenantContext`, existing HR Core models, and the private file-storage abstraction where appropriate; do not move or duplicate Phase 2 business rules.

No external dependency is currently required. A mobile platform attestation provider, liveness/face service, object-storage service, and antivirus scanner remain separate procurement/architecture decisions.

## Failure handling

- Invalid or ineligible commands return a documented `4xx`; they must not partially update an attendance record.
- A response timeout after commit is safe to retry with the same idempotency key.
- Storage outage fails closed: no clock event is accepted without the required selfie.
- Scheduler/job failure is observable and retryable; missing occurrence generation must not silently classify an employee absent.
- Unexpected errors use the existing production-safe JSON behavior and must not expose SQL, file paths, or exception traces.

Detailed schema, API, privacy, and calculations are documented in the linked Phase 3 database, API, security, and calculation proposals.
