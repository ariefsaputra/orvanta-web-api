# Phase 3 — Attendance Test Strategy

Status: partial. Focused feature tests cover the Attendance Engine alongside employee invitation/account linking, Schedule & Shift Management, and the Phase 7 recorded-clock-in owner report. A guarded disposable-MySQL suite covers schema, rollback, constraints, clocking races, and retry compensation; it does not validate the new report. Scheduler-driven absent/missing-clock-out processing, correction workflows, and recaps remain future scope.

## Attendance Occurrence validation update — 2026-11-14

- Using PHP 8.4.24 with `phpunit.xml` configured for SQLite `:memory:`, `AttendanceEngineTest.php` passed 27 tests / 219 assertions and `AttendanceSchedulingTest.php` passed 11 / 87. The full default Unit+Feature suite passed 126 / 892; all reported zero skips and failures.
- MySQL Community 8.4.3 attendance integration is **not verified** by this update. One attempt reached PHPUnit with a missing guard and produced setup errors only. Subsequent attempts stopped before PHPUnit: the MySQL client reported `1046 No database selected`, and a PDO connection reported `1044 Access denied` for the application schema. The former shows a schema-selection failure; the latter shows the test user did not have effective schema access, but the provisioning cause of the missing grant is not yet isolated. No Attendance business assertions passed on MySQL in these attempts.
- The official MySQL 8.4.3 archive hash was verified. All task-owned disposable processes/datadirs were cleaned and port 3307 was confirmed free. No persistent database or `.env` database was used.
- Mailpit integration was not run because its required ports 1025/8025 were already occupied by the existing local Mailpit service; that service was not changed or stopped.
- **Gate remains open:** rerun Attendance and schedule integration on disposable MySQL after fixing and verifying the guard/database-selection preflight; run the full MySQL suite on a separate fresh schema before claiming MySQL validation complete.

## Attendance MySQL recovery — 2026-11-13

- MySQL Community 8.4.3 used a disposable ACL-restricted datadir, TCP loopback port 3307, a schema-scoped application account, `REPEATABLE-READ`, UTC and `utf8mb4_unicode_ci`. Laravel connection identity and the guard were verified before migrations. Separate schemas were used for attendance integration, the full suite and the earlier integration suites.
- After single-host recovery was added, attendance integration passed 11 tests / 368 assertions, scheduling integration passed 3 / 207, and the full default suite passed 126 / 892 on both MySQL and SQLite, with no reported skips or failures. The default suite excludes `tests/Integration`. Earlier, before recovery was added, invitation integration passed 13 / 354 and five non-Mailpit outbox integrations passed 5 / 132. The Mailpit integration was not rerun because its fixed ports were occupied by unidentified services.
- The original fixture had inconsistent keys and expected SQLSTATE `23000` for MySQL CHECK violations, which instead return `HY000` / 3819. The corrected assertions check exact SQLSTATE and MySQL error numbers. The scheduling rollback test now rolls back its dependent attendance migration first and reapplies in dependency order.
- A cross-tenant race exposed `40001` / 1213: InnoDB reported insert-intention waits on the occurrence unique-index supremum gap. Clock transactions retry concurrency failures up to three times; the durable intent and path are reused across attempts and reconciled after the command. Separate-process service tests cover same/different clock-in keys, differing same-key device payloads, clock-out races, a mixed clock-in/out race and separate tenants; they do not exercise parallel HTTP requests.
- That earlier run covered failed record/event/photo creation, failed photo storage, rollback compensation, retry, reported cleanup failure and missing-photo access. The earlier implementation left failed cleanup for manual reconciliation; the subsequent recovery implementation below supersedes that behavior.
- The disposable server, schemas, credentials and run-specific datadir were removed and port 3307 was free. The earlier `1044` schema-access error cannot be attributed conclusively because its logs were not retained.
- Both OpenAPI YAML documents parsed and passed custom structural, local-reference and operation-ID checks; these are not an official OpenAPI schema validation. All 80 registered API v1 method/path pairs have exact canonical OpenAPI matches. PHP syntax, targeted Pint and Composer validation passed.

## Parallel HTTP validation — 2026-11-13

- On a guarded disposable MySQL 8.4.3 server, two loopback PHP HTTP servers received simultaneous authenticated multipart requests while the employee row was locked. A test-only router verifies the effective MySQL target and private storage root before Laravel handles requests. Both requests remained in flight before release. The focused HTTP tests passed 2 tests / 80 assertions; the full attendance integration suite passed 13 / 447, with no reported skips or failures.
- Identical clock-in retries with one idempotency key yielded one creation and one replay; identical clock-out retries yielded two successful responses and one clock-out event. Different clock-in keys yielded one creation and one occurrence conflict. Assertions check the persisted occurrence, events and idempotency rows.
- These HTTP tests cover only the scenarios above. Mixed clock-in/out, different payloads using one key, cross-tenant races and independent occurrence resolution have not been tested with parallel HTTP requests; some are covered by the separate-process service tests described above.
- The default application suite was rerun after fixing a date-dependent schedule test fixture: SQLite and a separate freshly migrated disposable MySQL schema each passed 126 tests / 892 assertions, with no reported skips or failures. The original fixture used today's employee join/link dates while resolving a fixed past date; the fixture now sets both dates explicitly.
- Initial HTTP test runs did not use the intended isolated storage root. They may have left synthetic test images in the application's private attendance storage. Those files cannot be safely distinguished from pre-existing data by age alone and were not deleted; operators must verify ownership before any cleanup. The final rerun used the isolation preflight above and checked both stored photo counts and cleanup intents.

## Single-host selfie recovery operations

- Set `ATTENDANCE_SELFIE_HOST` to the exact result of PHP `gethostname()` on the **one** approved host; refresh Laravel configuration and restart web processes and the scheduler. Missing or mismatched values fail closed. All attendance writers and `attendance-photos:recover` must use the same local `hr-private` root. Multi-host, separate container filesystems and network/shared filesystems are unsupported. Prevent duplicate hostnames and configuration drift; the hostname check does not independently prove host uniqueness.
- Deploy with all attendance writers and recovery jobs stopped: older code does not use this lock or create intents and must never overlap the new version. Apply the additive migration before restarting only the new code. Do not roll back to older writers while reconciliation or attendance writes are active; stop all of them and resolve pending intents first.
- Keep the private root and its persistent `.attendance-selfie.lock` inaccessible to untrusted users. Never remove, replace, rename, or rotate this lock while any writer or recovery process is running. Verify native filesystem `flock` semantics on the deployment OS. All code and operators that write or reconcile attendance selfies must use this protocol; changing the private root while processes run is unsafe.
- Supervise the Laravel scheduler. It runs `attendance-photos:recover` every minute; operators may also run it with `--limit=100` (maximum 1000). A busy lock skips that run without treating an active writer as abandoned. Nonzero failures are logged with intent UUID and exception type, without paths or image contents; monitor the command and `failed_attempts`/`last_failed_at` for pending rows. Do not manually delete pending files or intent rows. Stop all writers and the scheduler before inspecting an unresolved or legacy orphan; verify all committed photo references before any approved manual action. This migration cannot discover files left by the former code before intents existed.
- PHP receives raw multipart uploads before application code executes; sanitized re-encoding now uses memory and creates no application staging file. Configure a dedicated, private PHP upload temporary directory with restricted permissions and no public serving. Normal PHP request cleanup handles raw uploads; after an abnormal PHP process exit, clean residual upload files only after all upload-capable PHP processes have been stopped and in-flight requests drained. The old implementation also staged sanitized files with an `orvanta-attendance-` prefix in the system temporary directory; inspect and remove those only under the same full-quiescence rule. Do not use age alone to delete potentially active uploads.
- The focused SQLite tests exercise partial writes, retained deletion failures and retry, a separate-process active lock, a writer process exiting while its transaction is open, committed-file preservation, nested transactions and rollback guard. The guarded MySQL attendance integration also passed after recovery was added. These tests do not prove MySQL commit ambiguity, forced termination or power-loss durability, deployment ACLs, or behavior on network storage.

## Test environments and safety

- Fast business-rule/API tests use isolated SQLite `:memory:` only where SQLite semantics are adequate.
- MySQL 8.4 integration tests use a newly initialized disposable server/datadir and schema-scoped account; verify the effective connection before any migration. Never point tests at `.env` development, staging, or production data.
- Run all Phase 1 and Phase 2 regression suites without weakening assertions.
- Use `Storage::fake` for behavior tests, plus a small filesystem integration test for private paths/headers. Fake storage does not prove production ACLs.
- Use deterministic clock/timezone control. Run scheduler and transaction/concurrency cases against MySQL, not only SQLite.

## Required automated coverage

### Employee invitation and account lifecycle

- Owner can invite only an employee in the selected tenant; recipient email is sourced from HR Core, request-supplied email/tenant is ignored, and invitation plus outbox intent commit or roll back together.
- Existing verified user can accept only with authenticated account email matching the invitation; new invite registration creates an unverified user without tenant or membership and does not reveal whether the account already existed.
- Unverified email cannot accept; completing Phase 1 email verification then authenticating permits acceptance only while invitation remains valid.
- Invitation expiry, cancellation, resend token-version rotation, old-token rejection, same-claimant idempotent acceptance, different-claimant replay rejection, duplicate resend, and no-partial-access failure cases are covered by feature tests. Actual concurrent acceptance still requires disposable MySQL validation.
- Invitation expires 72 hours after each committed delivery intent. Test exact expiry boundary, no more than 3 resend/reinvite intents for the same tenant+employee in every rolling 24-hour window, the 60-second cooldown between all delivery intents, and `429` plus `Retry-After`.
- Parallel resend/reinvite across different owners, IPs, invitation IDs, and new invitation UUIDs must serialize on the employee row and cannot exceed quota or cooldown; failed provider delivery still consumes the committed intent.
- Resend racing acceptance, cancellation racing delivery, and two invitations for the same employee are serialized. Resend-first invalidates the old token; acceptance-first prevents resend; concurrent acceptance yields exactly one membership/link.
- Cross-tenant invitation/resource IDs, invitation acceptance without `X-Tenant-ID` deriving only a capability-scoped tenant context, a supplied mismatched/forged tenant header, employee email change before send/acceptance, and invitation to inactive/archived employee are denied without exposing account or tenant existence.
- Employee A cannot read, punch, correct, or download Employee B's record/photo even if they submit B's UUID; cannot link themselves or claim another employee; one employee/user active-link cardinality is enforced under concurrency.
- Two employees concurrently accepting invitations for one user yield only one active employee link in that tenant; one employee cannot receive two pending invitations or acquire two active links.
- `employee` cannot access any Phase 2 HR Core owner route or tenant-wide attendance management/report route. Owner membership is not downgraded by employee invitation; owner is explicitly denied employee-self-service even when separately linked.
- Active employee can clock in/out and read own history. Inactive/resigned/archived employee cannot clock in or accept an invitation, may clock out only an already-open record, and may read own history/photos while account/membership/link remain active. Revoked membership/link blocks all employee access; disabled user account rejects existing tokens; changed login email never auto-links. No lifecycle action deletes attendance/history.
- Invitation outbox worker suppresses cancelled, expired, superseded-version, or email-digest-mismatched deliveries; retries use fresh signed URLs without persisting/logging the token; provider-accepted/worker-crash duplicate mail still allows one acceptance.
- Generic invitation registration responses/status/rate-limit behavior do not disclose account existence; invitation status is owner-tenant-scoped and excludes token, signature, recipient address, and raw outbox diagnostics.
- Existing account with matching verified email accepts; matching unverified account cannot accept until Phase 1 verification; an existing account with a different email cannot accept; duplicate account registration does not disclose existence. Disabled accounts cannot accept.
- Create/resend/cancel/accept/expiry and link-revocation audit events are tenant-scoped, append-only, and contain no signature, password, raw email, or provider response.

### Authorization and tenant boundaries

- Missing/malformed tenant header, no/inactive membership, revoked membership excluded from tenant resolution, unverified/disabled user, expired token, `owner`/`employee` roles, employee link active/revoked/expired, and no account-link/email inference. Acceptance is the only no-membership tenant-scope exception and requires a valid invitation capability.
- Employee can only access the linked employee's own record; cannot pass another employee ID, read a coworker's record, manage schedules, access tenant reports, or access another tenant.
- Employee cannot access HR Core management APIs; owner remains owner after invitation; unaffiliated `member` role is not treated as an employee authorization.
- Owner management and tenant reports are scoped to the selected tenant; cross-tenant IDs return non-disclosing `404`.
- Composite foreign keys reject cross-tenant employee links, work locations, schedule assignments, events, photos, records, idempotency keys, and correction requests.
- The additive tenant-membership status migration marks all existing rows active without changing roles; revoked memberships are excluded from tenant resolution; owner registration/authorization and migration rollback preserve existing Phase 1 behavior.
- Employee inactive/suspended/resigned/terminated statuses block new clock-in while not altering user/token state; verify only an already-open record can be clocked out. User disablement blocks existing tokens; membership/link revocation blocks reads and commands while preserving historical data.

### Configuration and effective schedule

- Implemented feature suite: owner timezone setup, fixed and flexible shifts, break serialization, empty break lists, seven-day schedules, tenant isolation for shifts/locations/schedules/assignments, employee-role denial, effective assignment replacement/history, overlap rejection, inactive employee and invalid HR-location rejection, and active-employee schedule resolution.
- Implemented resolver tests: fixed overnight shift, flexible shift without fixed boundaries, local ISO weekday, effective work-location and schedule changes, updated location timezone, missing schedule/location, inactive employee, DST spring-forward gap, and fall-back fold choosing the earlier instant.
- Guarded MySQL scheduling suite: all six tables passed InnoDB/collation, index, composite-FK column/type/character-set/collation, and nullability checks, plus rollback/reapply, history rollback guard, cross-tenant schedule-day rejection, and two independent concurrent assignment updates serialized by the employee row lock (3 tests, 199 assertions on disposable MySQL 8.4.3). See the final validation checklist for provisioning and full-regression evidence.
- Policy defaults, bounds, invalid timezone rejection, missing location configuration, inactive locations, coordinate/radius absence, and location timezone handling.
- Fixed and flexible shift validation, overnight shifts, break ordering/overlap, working and nonworking days, inactive shifts, schedule edits, and unique per-tenant codes.
- Effective-date inclusive boundaries, schedule assignment replacement, overlapping ranges under concurrent writes, HR assignment/location transfer, and a shift spanning a location assignment change.
- The locked single-occurrence rule: unique `(tenant_id, employee_id, work_date)`, with `work_date` computed in the effective work location's IANA timezone from the scheduled shift start; break and overtime never create occurrences.
- Two concurrent materializers/clock-ins for the same employee and local date create one occurrence only; one transaction wins the unique insert, the loser reloads it. Two separately configured shifts for that same employee/work date are rejected as unsupported split shift.
- No effective schedule assignment, no working day, or no active shift creates no occurrence; clock-in returns the stable not-scheduled failure. Changes to schedule assignments use the effective range for local `work_date`; future unclocked occurrences reconcile without changing the unique identity, while past/clocked snapshots remain unchanged.
- Identical UTC instants at two locations with different IANA timezones derive dates from each occurrence's effective location, not the tenant/device timezone. An effective HR location change selects the proper location for that work date without allowing a duplicate same-date occurrence.
- DST spring-forward gap and fall-back repeated-hour conversion against approved resolution rules.

### Clocking and idempotency

- Valid clock-in/out happy path with server timestamps and accepted evidence.
- Wrong state, duplicate clock-in, duplicate clock-out, clock-out without punch-in, simultaneous concurrent punches, employee lock contention, and terminal absent/incomplete states.
- Two simultaneous clock-in requests (same and different idempotency keys) resolve to the same occurrence and create at most one clock-in event; a second distinct command cannot duplicate the transition.
- Clock-out cannot select an occurrence in the request and resolves the sole open occurrence for the employee. For an overnight shift, next-calendar-day clock-out completes the prior-start-date occurrence; it does not create a new day's row.
- Two simultaneous clock-outs yield one accepted event; an exact retry returns the prior result. A reused key with changed payload/command conflicts. Unique punch-slot constraint prevents a duplicate punch event even if application concurrency handling regresses.
- A correction request points to the original occurrence and leaves its ID, work date, status, punch events, schedule/shift references, and calculations unchanged.
- Race membership revocation, link revocation, or user disablement against clock-in/out: operations serialize on the documented principal locks; a command committed after revocation/disablement is denied, while a command that commits first is retained. Revoked/disabled principals cannot clock out afterward.
- Exact replay with same key/payload returns same event/result; changed command/body/photo under a reused key returns `409`; concurrent same-key submissions create one accepted event.
- Client-supplied timestamp cannot backdate; stale/future capture, timezone spoof, invalid/missing `Idempotency-Key`, request size limit, retry after post-commit timeout.
- Rate limits are applied to employee and IP buckets through the shared cache; proxy spoofing is ignored unless source is allowlisted.
- Database failure after private file staging removes the new file; cleanup failure is surfaced; a storage failure cannot produce a successful punch.

### GPS and selfie security

- Latitude/longitude bounds, NaN/infinity, accuracy bounds, stale capture, exact geofence boundary, just-inside/outside, antimeridian/high-latitude calculation, and server ignores client distance/result.
- Inactive, wrong, or cross-tenant work location and HR assignment cannot be substituted by request fields.
- Image extension/MIME mismatch, malformed image, size limit, random file naming, EXIF removal, no public URL, private/no-store/nosniff headers, and path traversal inputs.
- Confirm an image decoder/re-encoder (for example an already-approved PHP image extension) is available for metadata stripping; do not claim EXIF removal or add a new package/extension without a separate dependency review.
- Cross-tenant/employee photo access denied; employee can access only their own approved photo and owner access follows the explicit policy.
- Mock-location and device metadata are treated only as untrusted risk signals; do not test them as proof of fraud prevention.

### Attendance calculations and lifecycle

- Grace threshold exact boundaries; late/early minutes; elapsed work duration; partial, full, paid, unpaid, clipped, and nonoverlapping break deductions.
- Regular and flexible shifts, late arrival, early departure, flexible earliest/latest start, core hours, required duration/deadline, and scheduled break calculations.
- Overnight shift starts on local `work_date` D and clocks out on D+1: elapsed UTC duration and break overlap are calculated once, with no second occurrence, duplicated duration, or duplicate overtime occurrence.
- Scheduler marks absent/missing checkout only after closure threshold on the original occurrence; jobs are idempotent and append one system event.
- Corrections cannot mutate attendance records/events; request reason/proposed fields are validated, pending history remains private, and no approve/reject route exists in Phase 3.
- Policy/shift/location edit after schedule occurrence leaves existing record snapshot and computed result unchanged.

### History, recap, and API contract

- Employee history pagination/date filters, daily/monthly aggregation and totals, month boundary/timezone behavior, max page size, allowlisted sort/filter, and tenant isolation.
- Recaps include scheduled occurrences and absent/missing states without double counting; multi-tenant empty results do not leak totals.
- Validate response schemas/examples, content types, stable status/error codes, `Retry-After`, and OpenAPI proposal path/method consistency.
- Ensure API resources never contain `tenant_id`, private paths, raw tokens, raw image data, or sensitive device identifiers.

## Security and regression audit

Review every endpoint's authentication, verification, tenant context, owner/employee authorization, query scope, body allowlist, private file path, rate limiter, error behavior, and audit event. Review migrations for tenant ownership, composite FKs, index names, delete behavior, and reversible/forward-safe rollout. Review query plans for tenant and date indexes with representative data volumes.

Run Phase 1 authentication/email-verification/tenant regression and the full Phase 2 HR Core suite after implementation. Run MySQL migrations, FK enforcement, uniqueness, concurrency/locking, file-flow compensation, and idempotency integration tests on disposable MySQL 8.4.

## External validation not covered by automated tests

Production proxy/network trust, shared-cache deployment, object/file storage ACLs and cross-node consistency, backup encryption and recovery, antivirus/scanning, mobile OS permission behavior, real GPS spoofing, Android/iOS attestation, liveness, privacy/legal retention, and accessibility/UX require separate deployment/product validation.
