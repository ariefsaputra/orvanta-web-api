# Phase 3 — Final Design Validation Checklist

Status: Employee invitation/account-linking, Schedule & Shift Management, and the Attendance Engine are implemented as additive slices. Attendance, schedule, invitation, and non-Mailpit outbox integrations and full default suites have passed on disposable MySQL 8.4.3; see the [attendance test plan](phase-3-attendance-test-plan.md) for counts and remaining validation gaps. The Mailpit integration and additional failure/race scenarios remain unverified. This does not mark Phase 3 complete.

## Implementation status

- Implemented: owner invitation create/list/status/resend/cancel; invite-specific registration and verified acceptance; membership/link activation; current employee profile/link status; owner link revocation; dedicated invitation outbox, worker validation/retry, and recovery.
- Implemented: work-location IANA timezones; fixed/flexible shifts and breaks; seven-day schedules; effective-dated employee schedule assignments and history; authenticated-user schedule resolution with local weekday and DST-aware UTC fixed-shift boundaries.
- Migrations include `2026_11_12_060600_create_employee_invitation_tables.php`, `2026_11_12_060601_create_employee_user_links_table.php`, `2026_11_12_123431_create_attendance_schedule_tables.php`, `2026_11_12_162114_create_attendance_engine_tables.php`, and `2026_11_12_215313_create_attendance_photo_cleanup_intents_table.php`. The account/membership status foundation is reused; no Phase 1/2 migration was edited.
- Implemented: server-derived attendance occurrences, clock-in/out, GPS validation, private selfies, attendance events, idempotency, basic calculations, and employee history.
- Not implemented: attendance recaps and correction requests.
- Same-claimant acceptance retry returns success only while the accepted membership and link remain active. A different claimant or revoked access conflicts; replay never restores access.
- Disposable MySQL 8.4.3 validation passed for invitation/account-linking, email outbox, and the expanded Schedule & Shift Management migration, metadata, rollback, tenant-FK, and concurrency assertions.

## Decision lock

| Topic | Locked rule |
|---|---|
| Invitation expiry | 72 hours from each committed delivery intent, UTC |
| Resend/reinvite allowance | At most 3 per tenant+employee in a rolling 24-hour window; applies across invitation IDs, owners, and IP addresses |
| Delivery cooldown | At least 60 seconds between any delivery intents for a tenant+employee, including initial send |
| Initial delivery | Does not consume one of the 3 resends; cancelling/recreating or re-inviting is a resend-equivalent and consumes quota |
| Invitation use | Single-use HMAC-signed capability bound to tenant, invitation, token version, expiry, and signing-key version |
| Existing/new account | Existing account must authenticate and verify matching email; new account registers via invite-only path and verifies email; neither path creates tenant access before acceptance |
| Email already in use | Never create/modify/link another account or disclose account existence; matching existing account signs in, unverified matching account completes normal verification |
| Owner | Owner cannot be linked for employee self-service and is never downgraded |
| Inactive/resigned/archived employee | Cannot clock in or start attendance; may clock out a pre-existing open record and read own history/photos while account, membership, and link remain active |
| Revocation | Revoking membership or account link blocks all employee access including history; records remain |
| Disabled user | Cannot log in, accept invitations, or access APIs with old tokens; account disable revokes tokens while retaining memberships/links/history for recovery |
| Key rotation | Separate versioned HMAC key rings for email digest and invitation signatures; old keys remain until no live invite, dedupe reference, outbox event/job/lease/retry, or related verification work needs them |
| Shift occurrence cardinality | At most one occurrence per `(tenant_id, employee_id, work_date)`; `work_date` is the effective location's local date when the shift starts |
| Overnight / split shift | Overnight shift remains one start-date occurrence through next-date clock-out; breaks are within that occurrence; split shift unsupported; overtime creates no occurrence |
| Occurrence creation/selection | Server derives/materializes from effective HR assignment, schedule assignment, weekday shift, location timezone, and tenant policy; employee cannot create or select an occurrence |
| Phase 1 compatibility | Additive status columns default/backfill active; no Phase 1 migration or request/response contract changes |

Detailed onboarding, locking, outbox, token, and race rules are in [Employee invitation flow](../architecture/phase-3-employee-invitations.md).

## Lifecycle and access matrix

| State | New clock-in/attendance | Clock out existing open record | Own history/photos | Tenant resolution |
|---|---:|---:|---:|---:|
| Active user + active employee + active membership/link | Allowed if schedule/evidence checks pass | Allowed | Allowed | Allowed |
| Inactive/resigned/terminated/archived employee; access principals active | Denied | Allowed for already-open occurrence | Allowed | Allowed |
| Revoked membership | Denied | Denied | Denied | Denied |
| Revoked employee link | Denied | Denied | Denied | Denied for this membership |
| Disabled user account | Denied | Denied | Denied | Denied; tokens revoked |
| Unverified account | Denied | Denied | Denied | Denied for protected routes |
| Owner membership | Never through self-service | Never through self-service | Owner reports only, not employee-self routes | Allowed for owner-only tenant APIs |
| Pending invite/no membership | Denied | Denied | Denied | No tenant context |

An invitee's acceptance route is the sole onboarding exception: it authenticates and verifies the user, validates the capability, then derives a single-operation tenant context from that capability. It does not use or bypass tenant context for any other API.

## Concurrency and abuse acceptance matrix

| Race/threat | Required serialization/control | Expected outcome |
|---|---|---|
| Two simultaneous invitations for same employee | Lock `(tenant_id, employee_id)`; unique generated pending-invitation key | One pending invite/outbox; other gets conflict |
| Parallel resend requests | Same employee lock; event-count and cooldown check in transaction | At most one delivery intent per cooldown; excess returns `429` |
| IP rotation or new invitation UUID | Quota keyed to tenant+employee across IDs/owners/IP; persisted append-only delivery events | 3 resend/reinvite intents per rolling 24 hours cannot be bypassed |
| Two accounts accept one invitation | Lock employee then invitation; compare-and-transition pending to accepted | One claimant/membership/link only |
| Two employees claim one user in same tenant | User/membership/link locks and unique active user link index | One active employee link only |
| Resend vs acceptance | Lock employee then invitation; verify token version/state | Resend-first invalidates old token; acceptance-first makes resend conflict |
| Revocation vs clock-in/out | Canonical employee → membership → link → attendance lock order; recheck under lock before commit | First committed transaction wins; after revocation, no new access/punch |
| Tenant context spoof/mismatch | Normal routes require active membership; acceptance derives one scope from signature | No arbitrary tenant selection or cross-tenant access |
| Token replay | Signature, current version, expiry, pending state, claimant and active access rechecked | No second membership/link; replay cannot restore revoked access |
| Outbox duplicate delivery | Unique invitation/version intent, worker state/version recheck, one-time acceptance | Duplicate email may arrive; only a still-valid capability can be accepted once |
| Worker and cancellation race | Final state/version/digest recheck immediately before send; cancellation invalidates token | Already-in-flight mail can arrive but its link is inert |
| Employee email changes | Compare current employee email using invitation's digest key version at send and acceptance | Old invite is suppressed/denied; owner must reinvite new address |
| Concurrent occurrence generation | Lock tenant employee; unique `(tenant_id, employee_id, work_date)`; reload winning row on duplicate key | One occurrence only |
| Two simultaneous clock-ins | Same employee/occurrence lock, state transition, idempotency fingerprint, unique punch slot | One accepted clock-in event; second is replay or conflict, never another occurrence |
| Two simultaneous clock-outs | Resolve same open occurrence and lock it; state transition and unique punch slot | One accepted clock-out; exact replay returns prior result |
| Overnight clock-out | Resolve open occurrence independently of current local date; retain shift-start `work_date` | Completes the same occurrence, no duplicate work date/record |
| Clock-in without schedule | Effective-date/weekday resolution before materialization | No occurrence row; `NOT_SCHEDULED` |
| Schedule/location timezone change | Resolve local date from effective location IANA timezone; snapshots retained after clock-in | Correct location-local date; existing occurrence identity and history unchanged |
| Correction request | Reference original attendance-record/occurrence ID; append-only proposal | No mutation or rekeying of the original occurrence |

## Phase 1 schema/contract compatibility

- Existing `tenant_memberships` primary key `(tenant_id, user_id)`, `role`, timestamps, and Phase 1 migrations remain unchanged.
- The prior additive membership-status migration adds `status` (`active`/`revoked`), `revoked_at`, and `revoked_by_user_id`; pre-existing rows are backfilled `active`.
- The prior additive user-status migration adds `account_status` (`active`/`disabled`); pre-existing users are backfilled `active`.
- Existing owner registrations therefore continue to create active owner memberships by schema default. Authentication and tenant resolution preserve current behavior for all active rows.
- Tenant relation, `ResolveTenantContext`, owner middleware, and all protected authentication paths must require active membership/account. API payloads remain unchanged.
- Membership/link revocation preserves rows for historical FK integrity. The migration down path must refuse to discard non-default security state; rollback must keep an authorization guard that still blocks revoked rows.
- The account/membership status foundation, active-account middleware, active tenant listing/resolution, owner authorization, generic disabled-account login rejection, and transactional token revocation/reactivation behavior predate this slice. Employee invitation/link migrations and attendance authorization checks are implemented.
- Phase 1 public registration cannot be reused for employees: it creates a tenant and owner role. Invite-specific registration creates an unverified user plus Phase 1 verification outbox intent, no tenant/membership/token.
- Phase 1 user-bound `email_outbox` remains unchanged. A dedicated invitation outbox is necessary because an invitee may not have a `users` row.

The invitation migrations have been applied by the SQLite `RefreshDatabase` feature suite and fresh migrations on disposable MySQL 8.4.3. No Phase 1/2 migration was edited.

## ERD relationship review

- Every invitation, invitation event/outbox, account link, attendance, schedule, photo, and correction record is tenant-scoped.
- Invitation references employee and inviter membership; outbox and audit events reference the invitation; accepted claimant references a same-tenant membership through `(tenant_id, claimed_user_id)`.
- Employee link references a tenant employee and same-tenant membership; that membership provides the user relation. Active generated unique keys enforce one active link per employee and one per tenant/user.
- Invitation acceptance writes employee membership and account link in one transaction. Composite tenant-aware FKs and role/status/email checks are required; FK alone cannot enforce role, verified email, or active account.
- Resend quota depends on append-only tenant+employee delivery events, not mutable outbox state.
- `attendance_records` is the occurrence entity and has unique `(tenant_id, employee_id, work_date)`. Composite FKs bind its employee, HR assignment/location, employee schedule assignment/work schedule, schedule weekday/shift, and tenant. The application must verify effective-date coverage and that the stored weekday matches the location-local `work_date`.
- Punch events use a nullable `punch_slot` with unique `(tenant_id, attendance_record_id, punch_slot)`; non-punch rows keep it `NULL`, allowing multiple correction/system events. A MySQL 8.4 CHECK enforces event/slot agreement. Record locks and state transitions remain necessary.
- The diagram describes conceptual/composite FKs; confirm every composite reference has matching unique parent keys and compatible MySQL types/collations when schema is implemented.
- Locked MVP rule: `attendance_records` is one occurrence per employee/local shift-start work date. The user has approved the cardinality; split shifts are excluded.

## Permission matrix review

| Operation | Owner | Employee | Invitee before acceptance |
|---|---:|---:|---:|
| HR Core and attendance configuration | Yes, owner-only | No | No |
| Invite/list/resend/cancel employees | Yes, selected tenant only | No | No |
| Tenant attendance reports/recaps | Yes | No | No |
| Employee profile/account-link status | No employee-self route | Own only | No |
| Clock-in/out | No employee-self route | Own only, active employee; exception for closing open occurrence | No |
| Own history/photo/correction requests | Owner report permissions only | Own only while account/membership/link active | No |
| Accept invitation | No self-service owner link | N/A | Only with verified matching account and valid capability |

## Open decisions and readiness gate

### Implementation validation items

- Effective-date intervals are inclusive; a new future assignment closes a previous open interval at the preceding date and rejects any other overlap. Attendance policy seed defaults remain design-only.
- Attendance idempotency response/key retention and terminal invitation outbox retention.
- Guarded attendance integration covers occurrence and punch uniqueness, tenant-aware foreign keys, enforced CHECK constraints, metadata and migration rollback/reapply. Parallel HTTP tests cover identical clock-in/out retries and different-key clock-in conflicts; other parallel HTTP and independently racing occurrence-resolution scenarios remain unverified.
- Invitation/account-linking and Schedule & Shift Management MySQL gates were validated for the implemented slices; the scheduling suite was rerun after the cleanup migration. The latest invitation and non-Mailpit outbox results predate that migration, and Mailpit was not rerun.
- Schedule generation and clock commands must agree on timezone/work-date derivation and effective assignment resolution; MySQL uniqueness alone cannot enforce IANA timezone weekday calculations.

### MySQL 8.4 compatibility assessment

- The occurrence key is an ordinary InnoDB composite unique index on non-null `(tenant_id, employee_id, work_date)`; no generated column or functional index is needed. It prevents duplicate occurrence rows regardless of concurrent scheduler/clock-in writers.
- Tenant-aware composite foreign keys are supported when each referenced tuple has a matching unique/primary parent index with identical column order and compatible types, lengths, signedness, and collations. Required alternate unique indexes on Phase 2 parent tables are additive and must be checked for existing duplicates before deployment.
- The nullable `punch_slot` unique index allows multiple `NULL` values for non-punch events while permitting only one non-null `clock_in` and one `clock_out` per occurrence. MySQL 8.4 supports enforced CHECK constraints for slot/event-type agreement. The application still locks rows and enforces legal state transitions.
- The location-local weekday and shift-start date cannot be proven by the occurrence unique index or FK; application generation validates them and stores the IANA timezone snapshot. Existing generated active-link uniqueness indexes are separate from occurrence cardinality and still need MySQL integration validation.
- Invitation/account-linking and attendance DDL were exercised on disposable MySQL 8.4.3.

### Production/release gates

- Legal basis/notice and retention/erasure/hold policy for selfies, precise location, invitations, and attendance records.
- Production private storage ACL, cross-node access, backup encryption/recovery, malware scanning control, shared-cache and trusted-proxy validation.
- Privacy, accessibility, mobile location permission, and real-device validation.

## Validation evidence and scope

- Latest parallel HTTP verification passed 2 tests / 80 assertions; the complete attendance integration suite passed 13 / 447. A test-only router enforces the disposable database and private storage targets before request handling. Earlier HTTP attempts may have left synthetic files in the application private storage and require ownership verification before cleanup; see the [attendance test plan](phase-3-attendance-test-plan.md).
- After the single-host cleanup-intent implementation, disposable MySQL 8.4.3 passed attendance integration (11 tests / 368 assertions), scheduling integration (3 / 207), and the default full application suite on a separate fresh schema (126 / 892). The SQLite default suite also passed 126 / 892. These runs reported no skips or failures. The integration directory is not included in the default suite. See the [attendance test plan](phase-3-attendance-test-plan.md) for limitations and the earlier invitation/outbox results.
- Earlier design review validated the attendance proposal (32 paths, 40 operations, 266 local references at that revision); it did not validate application migrations or attendance code.
- Fresh migration of the complete schema and invitation/account-linking rollback/reapply paths passed on disposable MySQL 8.4.3. The earlier schedule-specific disposable run passed fresh migration, schedule rollback/reapply, rollback guard, cross-tenant FK rejection, and assignment concurrency before the test-only coverage expansion. Phase 1/2 migrations were not edited, and Phase 1 API contracts remain unchanged.
- Guarded MySQL invitation integration suite: 13 tests passed, 354 assertions. Coverage included InnoDB/generated columns, tenant-aware foreign keys, unique constraints, nullable columns, migration rollback guards, account/link atomicity and history, concurrent invitation create/accept/link/resend/cancel, rolling resend limits, and outbox worker races.
- The earlier invitation/account-linking regression baseline was 88 tests and 586 assertions on disposable MySQL and SQLite `:memory:`; its focused invitation feature file had 9 tests and 63 assertions.
- The MySQL runs verified server 8.4.3, `REPEATABLE-READ`, UTC, loopback-only `127.0.0.1:3307`, `utf8mb4_unicode_ci`, and binary logging disabled. The guarded integration run used schema `orvanta_phase14d_it_20261112151840_bfdac36d`; the full regression run used `orvanta_phase14d_it_20261112152603_623c5302`. Each had its own temporary datadir under `storage/framework/testing/` and a dedicated account with schema-scoped DDL/DML grants. `MAIL_MAILER=array` was used; no real email was sent and no `.env` database was accessed. Both servers, datadirs, and generated credentials were removed after validation.
- Latest disposable MySQL recovery environment: MySQL Community 8.4.3, loopback-only `127.0.0.1:3307`, `REPEATABLE-READ`, UTC, `utf8mb4_unicode_ci`, and binary logging disabled. The integration schema `orvanta_phase14d_it_20261112223804_6a113b4a_integration` and full-regression schema `orvanta_phase14d_it_20261112223804_6a113b4a_full` were separate and were served from disposable datadir `storage/framework/testing/orvanta-phase-3-schedule-recovery-20261112223804_6a113b4a`. Laravel's effective host, port, database, dedicated user, server version, datadir, and schedule guard value were verified before tests. Each account was schema-scoped; `TRIGGER` was granted only to the integration account because the outbox test creates a temporary trigger. MySQL initialization creates `root@localhost`, so a one-time ACL-restricted init file provisioned random credentials and schema accounts without relying on TCP root authentication. No `.env` database or external email provider was used; the delivery test used local Mailpit only.
- Concurrency paths use row locks and database transactions, but Laravel transactions currently use the default single attempt. The tested parallel cases completed consistently; no forced deadlock/retry scenario was run. A deadlock rolls back and propagates for caller retry (acceptance is idempotent for the same claimant); bounded server-side retry policy remains a production decision.
- Current SQLite verification after test expansion: `AttendanceSchedulingTest.php` previously passed with 11 tests and 87 assertions; the full SQLite `:memory:` application suite was rerun and passed with 99 tests and 673 assertions, with zero failures or skips. The effective test connection was SQLite `:memory:`.
- Earlier disposable MySQL baseline, before test expansion: `AttendanceSchedulingMySqlIntegrationTest.php` passed with 3 tests and 86 assertions; the full MySQL application suite passed with 96 tests and 634 assertions, with zero failures or skips. That run verified six InnoDB schedule tables, the then-covered unique/FK/nullability metadata, migration rollback/reapply and rollback guard, cross-tenant composite-FK rejection, and serialized assignment creation from independent connections. It did not include the later composite-column type/collation assertions or three new SQLite regression cases.
- Recovery root causes were provisioning/test-target mismatches, not schedule business-logic failures: the schedule guard requires a datadir name containing `orvanta-phase-3-schedule-` and a matching guard table/value in the exact schema under test; the first recovery datadir did not meet that prefix check. The outbox integration creates a trigger, so its first run was denied by the deliberately minimal account; granting schema-scoped `TRIGGER` only to the integration user resolved it. The final run verified TCP readiness, process/datadir identity, schema prefix and guard before PHPUnit. The MySQL primary index is reported as `PRIMARY`; the test now validates the composite primary-key columns and their order instead of expecting a custom index name.
- Latest MySQL results: `AttendanceSchedulingMySqlIntegrationTest.php` passed (3 tests, 199 assertions); `EmployeeInvitationMySqlIntegrationTest.php` passed (13 tests, 354 assertions); and `EmailOutboxMySqlIntegrationTest.php` passed (6 tests, 181 assertions), all with zero failures or skips. On a separate newly created schema, all 14 migrations completed and the configured Unit+Feature application suite passed (99 tests, 673 assertions, zero failures or skips). The full SQLite `:memory:` suite also passed (99 tests, 673 assertions, zero failures or skips). `phpunit.xml` does not include `tests/Integration`; those 22 integration tests were run explicitly. After validation, the disposable processes, datadir, schemas/accounts, bootstrap file, and downloaded MySQL archive were removed; port 3307 was free and Laragon PIDs 28488/7088 remained present. No migration or regression test used a persistent database.
- Assignment concurrency in the earlier MySQL baseline ran under `REPEATABLE-READ`. The service transaction locks the employee and existing schedule assignments before checking/replacing effective-date intervals; the concurrent test confirmed one conflicting writer is rejected. No forced deadlock/retry scenario was run, and the service does not configure automatic transaction retries.
- Targeted Pint and PHP syntax checks passed for the modified MySQL integration test; `composer validate --no-check-publish` passed. Both OpenAPI documents passed YAML parsing and repository-local structural checks for OpenAPI 3.1.0, operation/response shape, unique operation IDs per document, required path parameters, and resolution of all local references. The canonical contract covers all 73 registered API v1 route/method pairs with no missing or extra pairs; schedule coverage is 12/12 operations. Local reference totals were 466 in `openapi.yaml` and 265 in `openapi-phase-3-proposal.yaml`. No separate official OpenAPI schema-validator was run.
- A scoped security review of Schedule & Shift Management reported no substantiated vulnerabilities. It covered tenant isolation, owner authorization, mass assignment, IDOR/nested resources, effective dates, employee access, SQL injection, rate limiting, and error disclosure.
- The prior scoped invitation/account-linking security review reported no critical/high findings. MySQL concurrency testing exposed a stale-snapshot read on same-user acceptance replay; membership and link checks now use locking current reads, and the concurrent acceptance test passes. The resend quota path also uses locking current reads.
- The full MySQL suite exposed a feature assertion that queried a plaintext email column intentionally absent from the outbox; it now verifies the column is absent. Resend/cancel concurrency assertions now allow either valid serialized ordering while requiring final cancellation and no pending delivery.

**Readiness rule:** The implemented invitation, scheduling and attendance slices have SQLite and disposable MySQL evidence, subject to the limitations above. Some parallel HTTP races, the latest full integration set including Mailpit, and production single-host storage and scheduler controls remain unverified. Phase 3 is not complete.
