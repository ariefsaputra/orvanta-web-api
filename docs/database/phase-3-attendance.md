# Phase 3 — Attendance Database Design

Status: partial. Employee invitation/account-linking, Schedule & Shift Management, and the Attendance Engine policy/occurrence/event/photo/idempotency/audit schema are implemented by additive migrations. Attendance corrections and reports remain design-only. SQLite results are verified; current Attendance Engine disposable-MySQL evidence is pending and must not be inferred from SQLite or earlier schedule-only runs.

## Design invariants

- Every attendance business table carries `tenant_id`; every tenant-owned foreign key includes it.
- Cross-tenant links are rejected by composite foreign keys, not only request validation.
- `employees`, `employee_assignments`, `work_locations`, `company_profiles`, `tenants`, `users`, and `tenant_memberships` remain Phase 1/2 sources. Do not duplicate their identities.
- Employee and login account remain separate. Each active employee must have one verified user, an active `employee` membership, and one explicit tenant-scoped link before attendance self-service.
- Effective dates and local work dates are `DATE`; punch/event instants are UTC `DATETIME(6)`/timestamp with microsecond precision, serialized as RFC 3339 UTC.
- Records needed for history use restrictive FKs and no hard-delete API. Only future, unused configuration can be deactivated.
- One `attendance_records` row is the scheduled occurrence and its resulting attendance record; there is no separate employee-created occurrence table or endpoint.
- Unique `(tenant_id, employee_id, work_date)` enforces the locked maximum of one shift occurrence per employee per local shift-start date. `work_date` is derived in the effective HR work-location timezone; overnight clock-out stays on the same row.
- A schedule break belongs to the selected shift/occurrence. Split shifts on one local work date are unsupported; overtime never creates another occurrence.
- Attended records snapshot the relevant schedule, policy, timezone, and location values so changes cannot recalculate history silently.

## Proposed entities and fields

### Identity and policy

| Table | Principal fields and constraints |
|---|---|
| `employee_invitations` (implemented) | UUID `id PK`, `tenant_id`, `employee_id`, `invited_by_user_id`, `recipient_email_hmac CHAR(64)`, `digest_key_version`, `signing_key_version`, `status` (`pending`, `accepted`, `cancelled`, `expired`), `token_version`, `expires_at` (72 hours from each committed delivery intent), nullable `claimed_user_id`, `accepted_at`, `cancelled_at`, timestamps, and stored generated `pending_employee_id`. Composite FKs to `(tenant_id, employees.id)`, inviter membership, and nullable claimant membership `(tenant_id, user_id)`. Index `(tenant_id, employee_id, status, expires_at)` and `(status, expires_at)`; unique `(tenant_id, pending_employee_id)` ensures one pending invitation. Store a keyed digest, not a duplicate plaintext email. |
| `employee_invitation_outbox` (implemented) | UUID `id PK`, `tenant_id`, `invitation_id`, `delivery_version`, `delivery_kind` (`initial`, `resend`, `reinvite`), status/attempt/dispatch/lease/retry/terminal timestamps and sanitized error fields following Phase 1 outbox lifecycle. Unique `(tenant_id, invitation_id, delivery_version)`; composite FK to invitation. Jobs/outbox store only invitation/version identifiers; the worker creates the short-lived signed URL at send time. It does not reference `users`, because a new invitee may not have an account. |
| `employee_invitation_events` (implemented) | UUID `id PK`, `tenant_id`, `employee_id`, nullable `invitation_id`, nullable actor membership, event type, `delivery_kind`, token version, UTC `occurred_at`, and sanitized context. Composite FKs to employee, invitation, and nullable actor membership; append-only. Index `(tenant_id, employee_id, event_type, occurred_at)` supports authoritative rolling resend/cooldown checks across invitation IDs. Never store signature, recipient address, password, or raw provider response. |
| `employee_user_links` (implemented) | `id UUID PK`, `tenant_id`, `employee_id`, `user_id BIGINT`, `effective_from DATE`, nullable `effective_to`, nullable `revoked_at`, `created_by_user_id`, timestamps, stored generated `active_employee_id` and `active_user_id`. Composite FKs to `(tenant_id, employees.id)`, tenant membership, and creator membership. Unique `(tenant_id, active_employee_id)` and `(tenant_id, active_user_id)` enforce one active link per employee and one active employee link per user/tenant; tenant-scoped effective-date indexes support lookup. |
| `attendance_policies` | One row per tenant (`tenant_id PK/FK`), default `max_gps_accuracy_meters=50`, `capture_freshness_seconds=120`, `early_clock_in_minutes=60`, `late_clock_in_cutoff_minutes=240`, `missing_clock_out_grace_minutes=120`, `selfie_max_bytes=5242880`, timestamps. Selfies are mandatory on both punch types and are not disabled by policy. |
| `attendance_location_settings` (implemented) | UUID `id`, `tenant_id`, `work_location_id`, IANA `timezone`, timestamps; unique `(tenant_id, work_location_id)`, composite FK to `work_locations` with restricted deletion. The current migration stores timezone only; policy overrides remain design-only. Timezone is server-validated. Coordinates/radius remain sourced from HR Core `work_locations`. |

### Existing additive authentication/tenancy foundation

- Add `tenant_memberships.status` (`active`/`revoked`, default `active`), nullable `revoked_at`, and nullable `revoked_by_user_id` to support immediate membership revocation. Explicitly backfill every existing membership to `active`. Preserve the existing `(tenant_id, user_id)` primary key, role values, and row history. Tenant resolution, tenant selection, and owner checks must require `status=active`.
- Add `users.account_status` (`active`/`disabled`, default `active`) and explicitly backfill existing users to active. Login and centralized bearer-token authorization reject disabled accounts; account disablement revokes current Sanctum tokens. Memberships, employee links, and attendance history remain for audited recovery.
- The account and membership status columns are already available from the earlier additive foundation. The invitation/link implementation does not recreate or alter them, does not edit Phase 1/2 migrations, and does not change Phase 1 request/response shapes. Existing owner accounts/memberships remain active and retain their owner role.
- Migration rollback must not reactivate revoked membership or enabled-account state by dropping these columns. Guard rollback when non-default status rows exist; require an explicit retention/reconciliation plan, and keep the authorization guard active during application rollback.

### Shifts and schedules

| Table | Principal fields and constraints |
|---|---|
| `attendance_shifts` (implemented) | UUID `id`, `tenant_id`, tenant-unique `code`, `name`, `kind` (`fixed`/`flexible`), fixed local `start_time`/`end_time`/`ends_next_day`, flexible `earliest_start_time`/`latest_start_time`/`core_start_time`/`core_end_time`/`required_work_minutes`, late/early grace, `is_active`, timestamps. Fixed and flexible field sets are mutually exclusive and server-validated. Tenant/id alternate unique key supports composite children. |
| `attendance_shift_breaks` (implemented) | UUID `id`, `tenant_id`, `shift_id`, `start_offset_minutes`, `end_offset_minutes`, `is_paid`, `sort_order`, timestamps. Composite FK to shift; unique `(tenant_id, shift_id, sort_order)`. Offsets are measured from shift start and may pass midnight; at most 10 ordered, non-overlapping breaks are accepted. |
| `attendance_work_schedules` (implemented) | UUID `id`, `tenant_id`, tenant-unique `code`, `name`, `is_active`, timestamps. A schedule is a seven-day weekly recurrence template; it does not duplicate employee or tenant identity. |
| `attendance_work_schedule_days` (implemented) | `tenant_id`, `work_schedule_id`, `day_of_week` (ISO 1–7), `is_working_day`, nullable `shift_id`, timestamps. Primary key `(tenant_id, work_schedule_id, day_of_week)` plus tenant-aware FKs to schedule and shift. Working days require an active shift; nonworking days require no shift. |
| `employee_schedule_assignments` (implemented) | UUID `id`, `tenant_id`, `employee_id`, `work_schedule_id`, `effective_from`, nullable `effective_to`, nullable `created_by_user_id`, timestamps. Composite FKs to employee, schedule, and creator membership; alternate unique `(tenant_id, id, employee_id, work_schedule_id)`; indexes support employee/schedule date lookup. The service serializes changes on the employee row, closes a prior open interval when a replacement starts, and rejects overlaps. |

The additive scheduling migration is `2026_11_12_123431_create_attendance_schedule_tables.php`. It creates InnoDB tenant-owned tables and refuses rollback if any scheduling table contains configuration or assignment history. No Phase 1/2 migration or existing database data is modified. The resolver is application logic; no employee-controlled occurrence table or endpoint was added.

The location for an occurrence comes from the employee's effective-dated Phase 2 `employee_assignments` row. This avoids creating a second employee-location relationship.

### Dated attendance and audit

| Table | Principal fields and constraints |
|---|---|
| `attendance_records` | UUID `id` (also immutable occurrence ID), `tenant_id`, `employee_id`, local shift-start `work_date`, `schedule_day_of_week` (ISO 1–7), `status`, required `employee_assignment_id`, `employee_schedule_assignment_id`, `work_schedule_id`, `shift_id`, and `work_location_id`; location IANA `timezone`; planned local values and UTC `scheduled_start_at`/`scheduled_end_at`; immutable `rule_snapshot` JSON; nullable UTC clock-in/out instants; calculated `late_minutes`, `early_departure_minutes`, `worked_minutes`, `unpaid_break_minutes`; timestamps. Unique `(tenant_id, employee_id, work_date)` and composite FKs for each source. The schedule-assignment FK maps `(tenant_id, employee_schedule_assignment_id, employee_id, work_schedule_id)` to `(tenant_id, id, employee_id, work_schedule_id)`; a schedule-day FK includes tenant, schedule, weekday, and shift. An HR-assignment FK maps `(tenant_id, employee_assignment_id, employee_id, work_location_id)` to the matching tenant/assignment/employee/location tuple. Indexes `(tenant_id, work_date, status)`, `(tenant_id, employee_id, work_date)`, `(tenant_id, work_location_id, work_date)`. |
| `attendance_events` | UUID `id`, `tenant_id`, `attendance_record_id`, event type (`scheduled`, `clocked_in`, `clocked_out`, `marked_absent`, `marked_missing_clock_out`, `adjustment_requested`), nullable `punch_slot` (`clock_in`, `clock_out`; null for non-punch events), nullable actor user scoped to a same-tenant membership, `occurred_at` UTC, client capture timestamp, nullable latitude/longitude decimal, reported accuracy, server-computed distance, geofence outcome, sanitized device-risk signals, metadata JSON, timestamps. Composite FK to attendance record; unique `(tenant_id, attendance_record_id, punch_slot)`; CHECK requires the matching slot for clock-in/out and null for other events. Append-only at service/API layer. Do not persist tokens or raw device fingerprints. |
| `attendance_photos` | UUID `id`, `tenant_id`, `attendance_event_id`, private randomized `storage_path`, detected MIME, byte size, SHA-256 integrity digest, upload timestamp, optional image dimensions. Composite FK to event; no public URL. Retention/erasure needs an approved policy. |
| `attendance_photo_access_events` | UUID `id`, `tenant_id`, `attendance_photo_id`, `actor_user_id`, and UTC `accessed_at`. Composite FKs to the private photo and same-tenant membership; indexed by photo/time and append-only to audit authorized downloads. |
| `attendance_adjustment_requests` | UUID `id`, `tenant_id`, `attendance_record_id`, `employee_id`, requester user, `reason`, nullable proposed clock-in/out instants, `status` (`pending`, future `withdrawn`/`applied`/`rejected` only after a separately approved workflow), timestamps. Composite FKs to record/employee. API in Phase 3 creates and reads pending requests only; no decision or mutation endpoint. |
| `attendance_idempotency_keys` | UUID `id`, `tenant_id`, `employee_id`, `key` (bounded opaque string), `command_type`, SHA-256 `request_fingerprint`, `attendance_record_id`, response status/body or stable result reference, `created_at`, `expires_at`. Unique `(tenant_id, employee_id, key)`; composite FKs. Store only the minimum response needed for exact retry; never store selfie bytes in JSON. Expiry/cleanup retention is an open policy decision. |
| `attendance_configuration_events` | UUID `id`, `tenant_id`, nullable actor user, `subject_type`, `subject_id`, event type, changed field names, timestamp, sanitized context. Tenant index by subject/time. Append-only audit of owner changes; omit before/after personal data and secrets. |

The Attendance Engine migration is `2026_11_12_162114_create_attendance_engine_tables.php`; it is additive and refuses rollback while any attendance/configuration/photo-access history exists. No explicit `tenant_id`, `employee_id`, occurrence ID, or attendance-record ID supplied by an employee client is accepted for clocking. The server derives or resolves the identity and occurrence. IDs, JSON snapshots, effective dates, and unique values must be validated and constrained per tenant.

The additive `2026_11_12_215313_create_attendance_photo_cleanup_intents_table.php` migration adds `attendance_photo_cleanup_intents`: UUID primary key, restricted tenant FK, unique random private path, failure count/time, and timestamps. It indexes `attendance_photos.storage_path` for the committed-reference check. The intent has no FK to a photo or attendance event because it must commit before either exists and survive their rollback. Its rollback refuses to remove pending intents and then removes its index. The system reconciler is the controlled cross-tenant exception: each mutation is scoped by tenant and intent ID; its committed-path check spans tenants to avoid deleting any referenced file. The index is not a public lookup interface.

### Invitation transaction and secret handling

Invitation creation, delivery-outbox insertion, resend-version rotation, cancellation, acceptance, membership activation, and link creation are database transactions. A delivery worker checks invitation status/version/expiry and the current employee email digest before sending. The HMAC-SHA-256 capability signs a canonical purpose, invitation UUID, tenant UUID, token version, 72-hour expiry, and signing-key version. Email digest and capability signing use separate versioned key rings. Do not persist the raw token/signature or signed URL in either table or logs.

The Phase 1 `email_outbox` has a required `user_id` foreign key and current verification-only event handling, so an invitation cannot be represented there before account creation. Preserve it unchanged and add the dedicated `employee_invitation_outbox`; reuse its lifecycle principles (bounded dispatch, leases, retry/backoff, recovery, sanitized diagnostics). Delivery is at-least-once. Duplicate emails do not duplicate access because acceptance locks and consumes one pending invitation version.

On acceptance, in one transaction lock employee, invitation, user, membership, and link rows in a documented stable order; verify signature/key version, token version, expiry, pending state, exact normalized email match against both current employee address and verified user address, active employee and user account state, same tenant, and link uniqueness. Then create or reactivate the membership with role `employee` (or convert an existing non-owner `member` membership), create the active link, and set invitation `accepted`/`claimed_user_id`/`accepted_at`. Never downgrade an owner membership. If any check fails, no membership or link is committed. A verified existing account uses the same flow. New invite registration creates only an unverified user and verification outbox intent, not tenant access.

On create/resend/reinvite, lock the tenant-scoped employee row first and serialize the duplicate-pending check, expiry transition, quota check, cooldown check, invitation state update, audit event, and outbox insert. The initial send is not a resend. Allow at most three resend/reinvite intents for the employee in any rolling 24-hour window across invitation IDs and owners. Require 60 seconds between any delivery intents, including initial send. Cancel/recreate does not reset counters; re-invitation is counted. Rate-limit by owner and IP in shared cache as additional controls only. Persist a committed delivery-intent audit event before returning so IP rotation, distinct IDs, and parallel requests cannot evade the DB-enforced policy.

The link table should make active-link uniqueness explicit in MySQL 8.4 with nullable generated columns such as `active_employee_id = IF(revoked_at IS NULL AND effective_to IS NULL, employee_id, NULL)` and `active_user_id = IF(revoked_at IS NULL AND effective_to IS NULL, user_id, NULL)`, each under a tenant-scoped unique index. Historical rows with a non-null `effective_to` or `revoked_at` remain repeatable. Service validation must still check effective-date overlap and active employee/user state. A link is operational only when `effective_from <= current tenant-local date`, its end date is null or not passed, and `revoked_at IS NULL`.

Invitation states are `pending -> accepted`, `pending -> cancelled`, or `pending -> expired`; terminal states never reopen. Resend remains `pending` but increments `token_version` and replaces expiry with `now + 72 hours`, invalidating all earlier capabilities. Acceptance records the claimant and verified acceptance timestamp; failed attempts do not change state. Expiry can be derived from `expires_at` for authorization, with a scheduled worker or owner read transition to `expired` for reporting. Resend of an expired record is rejected; owner creates a new invitation which counts as a reinvite.

## Status transitions

`attendance_records.status`:

```text
scheduled -> clocked_in -> completed
scheduled -> absent
clocked_in -> missing_clock_out
```

`absent`, `completed`, and `missing_clock_out` are terminal for clock commands. A late submission after closure creates a correction request; it does not backdate an event. A correction decision/apply transition is deliberately omitted from Phase 3.

Arrival and departure results (`on_time`/`late`, `on_time`/`early`) are calculation fields, not processing states. A record with `status=completed` can still be late or early.

## Constraints and indexes

- UUID PKs and `(tenant_id, id)` unique keys on parent tables used by composite FKs. Add any required alternate unique indexes to Phase 2 parent tables only through new additive migrations; do not edit Phase 2 migrations.
- Tenant-scoped unique shift and schedule codes; unique day per schedule; unique `(tenant_id, employee_id, work_date)` for the sole occurrence; unique idempotency key per tenant/employee.
- Composite foreign keys from account link to employee and tenant membership, schedule assignment to employee/schedule, occurrence to the matching employee schedule assignment/work schedule/weekday/shift tuple and matching HR assignment/employee/work-location tuple, and event/photo/adjustment/idempotency to same-tenant parent rows. New additive unique indexes on Phase 2 parent tables may be needed for these exact referenced tuples; they must be introduced by new migrations and verified against existing rows. Application transaction validates effective-date coverage and that `schedule_day_of_week` matches the local weekday of `work_date`; FKs ensure source IDs and tenant agree but cannot evaluate the IANA timezone rule.
- The `(tenant_id, employee_id, work_date)` unique index is the final defense against duplicate occurrence rows under concurrent scheduler and clock-in materialization. A transaction locks the employee row before resolve/insert; on duplicate-key race, reload and validate the winner. No generated column is needed for occurrence uniqueness.
- Unique `(tenant_id, attendance_record_id, punch_slot)` protects one clock-in and one clock-out event per occurrence. `punch_slot` is nullable for other event types; MySQL/InnoDB unique indexes permit multiple `NULL` values. An enforced CHECK in MySQL 8.4 ties non-null slots to the matching `clocked_in`/`clocked_out` event type. State transitions and locks remain required.
- Composite foreign keys from invitation and invitation outbox to employee/tenant; claimant/actor references remain tenant-scoped where membership exists. Membership role `employee` is created only during verified acceptance.
- Append an invitation audit event for create/resend/cancel/accept/expiry transitions and an attendance configuration/account event for link revocation; operational outbox diagnostics remain separate from durable audit history.
- The database FK proves tenant/user membership row existence but cannot prove active status, string role, account status, or verified-email state. Service transaction must verify active membership, `role = employee`, `users.account_status = active`, and `users.email_verified_at IS NOT NULL`; authorization checks repeat these conditions on every request. Revocation keeps the membership row for link-history FK integrity, sets status to `revoked`, closes the link, and records the actor/time. Reacceptance of a new invitation may reactivate a revoked non-owner membership only after all checks pass.
- Restrict deleting source records referenced by history. HR Core uses soft-delete/deactivation; attendance configuration with history cannot be hard-deleted.
- Index by tenant plus work date/status, employee plus date, location plus date, effective range lookup columns, event order, and idempotency key.
- MySQL does not provide general exclusion constraints for overlapping effective-date ranges. Lock the employee/link and serialize create/update in transactions; use overlap predicates and tests. Unique constraints still protect identity and record races.
- InnoDB, approved `utf8mb4` collation, consistent UTC DB/session settings, reversible migrations, and explicit FK/index names.

## ERD

```mermaid
erDiagram
    TENANTS ||--o{ TENANT_MEMBERSHIPS : membership
    USERS ||--o{ TENANT_MEMBERSHIPS : member
    TENANTS ||--o{ EMPLOYEES : employs
    USERS {
        bigint id PK
        string account_status
        timestamp email_verified_at
    }
    TENANT_MEMBERSHIPS {
        uuid tenant_id PK, FK
        bigint user_id PK, FK
        string role
        string status
    }
    TENANTS ||--o| ATTENDANCE_POLICIES : configures
    TENANTS ||--o{ ATTENDANCE_LOCATION_SETTINGS : configures
    WORK_LOCATIONS ||--o| ATTENDANCE_LOCATION_SETTINGS : timezone
    TENANTS ||--o{ EMPLOYEE_USER_LINKS : links
    TENANTS ||--o{ EMPLOYEE_INVITATIONS : invites
    TENANTS ||--o{ EMPLOYEE_INVITATION_OUTBOX : owns_delivery
    TENANTS ||--o{ EMPLOYEE_INVITATION_EVENTS : owns_audit
    EMPLOYEES ||--o{ EMPLOYEE_INVITATIONS : invited_for
    TENANT_MEMBERSHIPS ||--o{ EMPLOYEE_INVITATIONS : invited_by
    EMPLOYEE_INVITATIONS ||--o{ EMPLOYEE_INVITATION_OUTBOX : delivery_intent
    EMPLOYEE_INVITATIONS ||--o{ EMPLOYEE_INVITATION_EVENTS : audit
    TENANT_MEMBERSHIPS o|--o{ EMPLOYEE_INVITATIONS : claimed_by
    EMPLOYEES ||--o{ EMPLOYEE_INVITATION_EVENTS : delivery_quota_history
    EMPLOYEES ||--o{ EMPLOYEE_USER_LINKS : linked_identity
    TENANT_MEMBERSHIPS ||--o{ EMPLOYEE_USER_LINKS : proves_membership
    TENANTS ||--o{ ATTENDANCE_SHIFTS : defines
    ATTENDANCE_SHIFTS ||--o{ ATTENDANCE_SHIFT_BREAKS : contains
    TENANTS ||--o{ ATTENDANCE_WORK_SCHEDULES : defines
    ATTENDANCE_WORK_SCHEDULES ||--|{ ATTENDANCE_WORK_SCHEDULE_DAYS : weekly_days
    ATTENDANCE_SHIFTS o|--o{ ATTENDANCE_WORK_SCHEDULE_DAYS : assigned_shift
    EMPLOYEES ||--o{ EMPLOYEE_SCHEDULE_ASSIGNMENTS : scheduled
    ATTENDANCE_WORK_SCHEDULES ||--o{ EMPLOYEE_SCHEDULE_ASSIGNMENTS : assigned
    TENANTS ||--o{ ATTENDANCE_RECORDS : owns
    EMPLOYEES ||--o{ ATTENDANCE_RECORDS : attends
    EMPLOYEE_ASSIGNMENTS ||--o{ ATTENDANCE_RECORDS : hr_snapshot
    EMPLOYEE_SCHEDULE_ASSIGNMENTS ||--o{ ATTENDANCE_RECORDS : schedule_snapshot
    ATTENDANCE_WORK_SCHEDULES ||--o{ ATTENDANCE_RECORDS : schedule_source
    ATTENDANCE_WORK_SCHEDULE_DAYS ||--o{ ATTENDANCE_RECORDS : scheduled_weekday_shift
    ATTENDANCE_SHIFTS ||--o{ ATTENDANCE_RECORDS : shift_source
    WORK_LOCATIONS ||--o{ ATTENDANCE_RECORDS : location_source
    ATTENDANCE_RECORDS ||--o{ ATTENDANCE_EVENTS : event_history
    ATTENDANCE_EVENTS ||--o{ ATTENDANCE_PHOTOS : evidence
    ATTENDANCE_RECORDS ||--o{ ATTENDANCE_ADJUSTMENT_REQUESTS : corrections
    ATTENDANCE_RECORDS ||--o{ ATTENDANCE_IDEMPOTENCY_KEYS : retries
    TENANTS ||--o{ ATTENDANCE_CONFIGURATION_EVENTS : audit
    EMPLOYEE_INVITATIONS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        bigint invited_by_user_id FK
        string recipient_email_hmac
        tinyint digest_key_version
        tinyint signing_key_version
        string status
        int token_version
        timestamp expires_at
        bigint claimed_user_id FK
        uuid pending_employee_id UK
    }
    EMPLOYEE_INVITATION_OUTBOX {
        uuid id PK
        uuid tenant_id FK
        uuid invitation_id FK
        int delivery_version UK
        string delivery_kind
        string status
        uuid lease_token
    }
    EMPLOYEE_INVITATION_EVENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        uuid invitation_id FK
        bigint actor_user_id FK
        string event_type
        datetime occurred_at
    }
    EMPLOYEE_USER_LINKS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        bigint user_id FK
        date effective_from
        date effective_to
        timestamp revoked_at
        uuid active_employee_id UK
        bigint active_user_id UK
    }
    WORK_LOCATIONS {
        uuid id PK
        uuid tenant_id FK
        decimal latitude
        decimal longitude
        int geofence_radius_meters
    }
    EMPLOYEE_ASSIGNMENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        uuid work_location_id FK
        date effective_from
        date effective_to
        string UK_tenant_assignment_employee_location
    }
    ATTENDANCE_SHIFTS {
        uuid id PK
        uuid tenant_id FK
        string kind
        time start_time
        time end_time
        boolean ends_next_day
    }
    ATTENDANCE_WORK_SCHEDULES {
        uuid id PK
        uuid tenant_id FK
        string code
    }
    ATTENDANCE_WORK_SCHEDULE_DAYS {
        uuid tenant_id PK, FK
        uuid work_schedule_id PK, FK
        tinyint day_of_week PK
        uuid shift_id FK
    }
    EMPLOYEE_SCHEDULE_ASSIGNMENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        uuid work_schedule_id FK
        date effective_from
        date effective_to
        string UK_tenant_assignment_employee_schedule
    }
    ATTENDANCE_RECORDS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK
        date work_date UK_tenant_employee_work_date
        tinyint schedule_day_of_week
        uuid employee_assignment_id FK
        uuid employee_schedule_assignment_id FK
        uuid work_schedule_id FK
        uuid shift_id FK
        uuid work_location_id FK
        string timezone
        datetime scheduled_start_at
        datetime scheduled_end_at
        datetime clocked_in_at
        datetime clocked_out_at
        string status
    }
    ATTENDANCE_EVENTS {
        uuid id PK
        uuid tenant_id FK
        uuid attendance_record_id FK
        string event_type
        string punch_slot UK_occurrence
        datetime occurred_at
    }
```

The diagram omits tenant foreign-key columns on every row and user/actor references for readability. Invitation, outbox, event, account-link, location-timezone, shift, weekly-schedule, schedule-day, employee schedule-assignment, attendance occurrence, punch event, photo, idempotency, and audit tables are implemented additively. Correction relationships remain design-only. An accepted invitation's claimant is constrained through `(tenant_id, claimed_user_id)` to a same-tenant membership, not merely to a global user row. Parent alternate unique keys required by occurrence constraints are `(tenant_id, id, employee_id, work_location_id)` on HR `employee_assignments` and `(tenant_id, id, employee_id, work_schedule_id)` on `employee_schedule_assignments`; schedule-day tuple constraints bind attendance rows to their saved weekday and shift.

## Migration and rollback considerations

The invitation/link tables are created by `2026_11_12_060600_create_employee_invitation_tables.php` and `2026_11_12_060601_create_employee_user_links_table.php`; attendance tables are created by `2026_11_12_162114_create_attendance_engine_tables.php`. No Phase 1/2 migration is modified. Down paths refuse to remove invitation, outbox, attendance, photo-access, audit, or link history. The membership/user status foundation predates these migrations, and the invitation/link implementation does not recreate or alter it. Existing employee/user pairs have no reliable association and are linked only through verified invitation acceptance; there is no automatic link backfill.

## Open design decisions and implementation gates

- **Locked occurrence decision:** one occurrence maximum per employee per local shift-start date; split shifts are unsupported. The key is `(tenant_id, employee_id, work_date)`.
- **Non-blocking implementation details:** attendance policy defaults are approved; idempotency retention and invitation outbox terminal retention remain operations policy decisions.
- **MySQL 8.4 validation still required:** verify implemented stored generated columns and their unique indexes, composite FK column order/types/collations, invitation claimant tenant membership constraint, and rollback guards on disposable MySQL. Attendance-specific validation also includes alternate composite parent keys, CHECK constraints, duplicate occurrence races, and nullable `punch_slot` uniqueness. No generated column is required for occurrence uniqueness.
- **Release/privacy gates:** approve selfie/location retention, legal basis/notice and erasure/hold procedures, production storage ACL/backup/recovery, shared-cache and trusted-proxy topology, file scanning control, and MySQL concurrency/deployment tests before production.
- **Locked choices:** invitation 72-hour expiry, max 3 resend/reinvite intents per employee per rolling 24 hours, 60-second delivery cooldown, no owner self-service, inactive employee clock-out/history behavior, additive membership/user status, versioned key retention, per-location IANA timezone, one-time capability and transactional outbox mechanics are in [the final checklist](../development/phase-3-final-validation-checklist.md) and [invitation flow](../architecture/phase-3-employee-invitations.md).

The occurrence cardinality architecture decision is locked. Other implementation and release gates remain tracked separately and do not reopen the attendance occurrence or invitation/account decisions.
