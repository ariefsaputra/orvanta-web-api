# ORVANTA Phase 3 — Attendance Product Requirements

Status: partial implementation. Employee invitation/account-linking, Schedule & Shift Management, the Attendance Engine occurrence/clocking/GPS/selfie/history slice, and a Phase 7 owner report of recorded clock-ins are implemented. Scheduler-driven absent/missing-clock-out processing, recaps, correction workflow, and mobile clients remain out of scope. This document does not declare Phase 3 complete.

## Objective

Provide a tenant-isolated, auditable, online-first attendance API for Flutter clients. An eligible employee clocks in and out using a server-validated location observation and a privately stored selfie. HR Core remains authoritative for employee lifecycle, effective-dated work location, and organization data.

## Scope

- Tenant attendance policy and attendance settings for work locations.
- Fixed and flexible shift definitions, working-day schedules, effective-dated employee schedule assignments, overnight shifts, and breaks.
- Owner-issued employee invitations, verified account onboarding, tenant-scoped employee membership, and explicit employee/account linking.
- Employee eligibility resolution from a verified account, active `employee` membership, active employee/account link, active employee status, HR Core assignment history, active work location, schedule assignment, and tenant policy.
- Online clock-in/clock-out, geofence evaluation, selfie evidence, idempotency, state transitions, and append-only event history.
- Daily/monthly employee history and owner recaps.
- Employee correction requests with preserved original records and no approval or application workflow.
- API contracts and implementation test design for future Flutter Android/iOS clients.

## Out of scope

Leave, holidays, approvals, overtime calculation, payroll, payslips, mobile UI, web dashboards, facial recognition, liveness detection, offline punch acceptance, and external device-integrity or scanning providers.

## Actors and access proposal

- **Tenant owner:** configures attendance policy, work-location settings, shifts, schedules, employee schedule assignments, views tenant attendance and recaps, and reads correction requests.
- **Tenant owner:** can invite employees and manage invitation lifecycle. Owners retain HR Core management access, but cannot use employee self-service attendance on the MVP, even if they are also an employee. Invitation acceptance never downgrades an owner membership.
- **Employee:** each active employee must have one verified ORVANTA user account, one active `employee` membership in the tenant, and one explicit link to that tenant's employee record. An employee can access only their own attendance and cannot access HR Core management.
- **Invited employee:** has no tenant membership or operational access until invitation acceptance is validated after email verification. Email matching alone never links an account.
- **System scheduler:** materializes scheduled attendance workdays and finalizes missed/incomplete records. System-generated actions are recorded distinctly from user actions.

`employee` is the minimum self-service role. It does not expand Phase 2's owner-only HR Core access or create a general permission system. There is no HR/admin clock-in or clock-out on behalf of an employee in the standard MVP flow.

## Core business rules

1. A request selects a tenant through the existing `X-Tenant-ID` membership check; the API never accepts tenant ownership from the request body.
2. The employee is derived from the authenticated user, selected tenant, active `employee` membership, and one active account link. Client-supplied employee IDs never authorize a self-service clock action.
3. An employee must be `active`, have exactly one effective HR Core assignment and schedule assignment for the shift's local work date, and be assigned to an active work location with attendance settings and usable coordinates/radius.
4. An employee has at most one shift occurrence per local `work_date`, uniquely keyed by `(tenant_id, employee_id, work_date)`. `work_date` is the local date on which the shift starts in the effective work location's IANA timezone. An overnight clock-out stays on that same occurrence; breaks are parts of its shift. Split shifts are not supported in MVP, and overtime does not create another occurrence.
5. Selfies are required for both clock-in and clock-out. No client-supplied attendance time is authoritative.
6. GPS must be available and sufficiently accurate. The server calculates distance from the stored work-location center. Employee self-service clock-in and clock-out outside the configured radius require a nonblank reason and record the outside result and reason in the immutable punch event. Other eligibility and evidence requirements remain unchanged.
7. One attendance record is also the immutable identity of its scheduled occurrence. It has the state transitions `scheduled → clocked_in → completed`; the scheduler may transition `scheduled → absent` or `clocked_in → missing_clock_out`. Clock-in and clock-out attach to this same record, including overnight shifts. Rejected commands do not change the record.
8. A clock command is atomic and idempotent. Reusing an idempotency key with the same command and payload returns the original outcome; changing command or payload with that key returns `409`.
9. Server receipt time in UTC is the official punch time. Client capture time is only a freshness signal. Offline timestamps cannot backdate or create punches; a delayed/offline case uses a correction request.
10. Correction requests append a reason and proposed values. They never rewrite a punch and remain pending until an explicitly approved future approval workflow exists.
11. Attendance records snapshot the schedule, timezone, work location coordinates, geofence, and applicable calculation rules used for the occurrence. The server derives or materializes occurrences only from the effective employee schedule assignment, that schedule's shift for the local weekday, the effective HR Core work-location assignment, and tenant policy. Employees cannot create or select an occurrence, employee ID, shift, or location in clock requests. A schedule/assignment change cannot create a second occurrence for the same employee and local work date; later edits do not rewrite historical results.
12. Attendance history and photos are private, tenant-scoped HR data. No public file URLs are returned.
13. Owner invitation creates no membership. Each invitation expires 72 hours after delivery intent creation. Resend is limited to 3 resend/reinvite intents per employee in any rolling 24-hour window, with at least 60 seconds between delivery intents. These controls are tenant+employee scoped across owners, IPs, and invitation IDs.
14. Existing accounts must authenticate with a verified email matching the invitation. New accounts use invite-specific registration and Phase 1 email verification; registration never creates a tenant or membership. If the email already belongs to an account, do not create or modify an account or disclose that fact; the rightful account can sign in and accept. An unverified existing account must complete the normal verification flow.
15. Invitation capabilities are single-use signed values bound to invitation ID, tenant, token version, expiry, and signing-key version. Resend increments token version and sets a new 72-hour expiry. Cancellation, acceptance, and expiry invalidate prior capabilities. The worker revalidates invitation state/version/expiry/email digest immediately before sending.
16. Invitation acceptance creates/activates the `employee` membership and account link atomically after email verification. A non-owner membership can be changed to `employee`; an owner membership cannot be changed and owner users cannot use employee self-service in this MVP. Transactions, row locks, active-link uniqueness constraints, and membership primary keys prevent duplicate access.
17. Inactive/resigned/terminated/archived employees cannot start new attendance. They may clock out an already-open attendance and read their own history/photos while their user account, membership, and link remain active. Revoked membership, revoked link, or disabled user account blocks all employee access, including history. These lifecycle changes never delete attendance history.
18. Changing the HR Core employee email invalidates pending invitations and requires a new invitation; it does not change an existing user account link. Changing the login email requires Phase 1 email reverification but does not auto-link/unlink the user. Disabled accounts cannot authenticate or accept; reactivation retains memberships, links, and attendance history.
19. Employee re-invitation after expiry/cancellation or after membership/link revocation is a new delivery intent and consumes the rolling resend/reinvite allowance and cooldown. Pending invitations cannot be duplicated. Account reactivation does not reset invite limits or restore revoked memberships.
20. Membership and user disablement use additive schema changes only. Existing memberships/accounts are backfilled as active; revoked memberships remain stored but are excluded from tenant resolution. Phase 1 request/response contracts and migrations remain unchanged.

## Attendance calculation outcomes

- Arrival outcome: `on_time` or `late`, determined from the scheduled start, allowed grace, and server clock-in.
- Departure outcome: `on_time` or `early`, determined from the scheduled end, allowed grace, and server clock-out.
- Processing state is separate: `scheduled`, `clocked_in`, `completed`, `absent`, or `missing_clock_out`.
- Worked minutes are derived by the server from actual elapsed time less the overlap with scheduled unpaid breaks. Overtime is not computed or represented as a payable entitlement in Phase 3.
- Flexible shifts use a permitted start window and required duration; the effective start is the server clock-in, subject to the configured window and core hours.

Detailed formulas and daylight-saving behavior are in [Attendance calculation rules](../development/phase-3-attendance-calculations.md).

## Design document set

- [Attendance architecture](../architecture/phase-3-attendance.md)
- [Attendance database design and ERD](../database/phase-3-attendance.md)
- [Attendance API specification](../api/v1-attendance.md)
- [Implemented API contract](../api/openapi.yaml), including schedule management; [Phase 3 proposal](../api/openapi-phase-3-proposal.yaml) for remaining attendance operations
- [Security and anti-fraud design](../security/phase-3-attendance.md)
- [Calculation rules](../development/phase-3-attendance-calculations.md)
- [Implementation test strategy](../development/phase-3-attendance-test-plan.md)

## Acceptance criteria and implementation status

Employee invitation/account-linking, schedule/shift configuration and resolution, attendance occurrence, clocking, evidence, and a recorded-clock-in owner report are implemented. Their MySQL integration and release validation gates are tracked separately and are not all complete. Absence recaps and correction requests remain future requirements.

- No client can read, punch, mutate, or download evidence across tenants or employee identities.
- Cross-tenant references are rejected by both application validation and MySQL composite foreign keys.
- Every accepted punch is paired with an authorized employee, one schedule occurrence, a server timestamp, an auditable validation result, and required private selfie evidence.
- Retries do not create duplicate clock events; conflicting duplicate keys do not alter a record.
- Attendance state transitions and recaps are deterministic across time zones, overnight schedules, and daylight-saving transitions.
- A rejected GPS/selfie/policy request creates no accepted attendance record or event; the sanitized security outcome can be monitored without retaining an unnecessary rejected selfie.
- Phase 1 registration, authentication, and verification contracts and Phase 2 HR Core behavior remain unchanged; invitation-specific registration is additive and does not create an owner tenant.
- Every active employee who is eligible for self-service has a verified linked account and active `employee` membership; membership is not granted before successful acceptance.
- Owner APIs configure IANA timezone by work location, fixed/flexible shifts and breaks, seven ISO-weekday schedule definitions, and effective-dated employee assignments. Schedule assignment changes preserve the prior interval and reject overlap.
- Server-side schedule resolution derives the employee from active membership/link, resolves effective HR assignment/location timezone and local weekday, and selects the effective schedule/shift. It does not create an attendance occurrence or accept employee-selected scheduling identity.
- An employee cannot access another employee's records or any HR Core management endpoint; revoking membership or the employee link blocks subsequent attendance access.
- The database and transaction design allow at most one occurrence per tenant, employee, and local shift-start date; duplicate materialization and simultaneous clock commands cannot create duplicate occurrences or punch events.
- Clock-in is bound to the server-resolved occurrence. Clock-out resolves the employee's existing open occurrence, even when its shift-start `work_date` was the prior local calendar day. Corrections keep the original occurrence reference and do not rewrite it.
- Owners cannot use employee self-service endpoints. Inactive employees cannot start attendance but may close an already-open record and read their own history while membership, link, and account remain active.
- Invitation resend/reinvite limits are enforced transactionally per tenant+employee, independent of source IP, invitation ID, or owner.

## Dependencies on Phase 1 and HR Core

- **Authentication/tenancy:** verified Sanctum user, active tenant membership, `X-Tenant-ID`, and request-scoped tenant context. Phase 1 public registration creates an owner tenant and cannot be reused for employee onboarding.
- **Employee account:** additive invitation, invitation-specific registration, and acceptance workflow creates the `employee` membership and account link only after verification. The existing email verification service remains authoritative; invitation acceptance is a separate, authenticated operation.
- **User lifecycle:** the additive account-status foundation is already implemented and reused by invitations. Login and bearer-token authorization reject disabled users without changing existing response shapes.
- **Transactional email:** Phase 1 `email_outbox` requires a `user_id` and currently handles verification events, so it cannot represent an invitation addressed to an employee with no user row. Preserve Phase 1 behavior and add a dedicated invitation-delivery outbox with invitation/version references; create it in the same transaction as the invitation. The worker generates a short-lived signed URL at send time and stores no raw invitation secret in outbox payloads/logs.
- **Employee:** UUID employee record and active employment status. Employee identity is not inferred from email; the HR Core email is only the invitation destination, not proof of account ownership.
- **Assignment history:** the effective-dated HR Core assignment for the shift's local work date supplies the department/position/reporting context and, critically, the work location.
- **Work location:** active location coordinates and `geofence_radius_meters` are used as the server-side geofence source. Phase 2 allows absent coordinates/radius, so such locations are attendance-ineligible until configured.
- **Timezone:** `company_profiles.timezone` can seed location timezone settings, but Phase 2 work locations have no timezone; each attendance location needs an approved IANA zone before scheduling.
- **Private files:** reuse the existing non-public HR file storage approach but isolate attendance selfies, validate image decoding, and verify storage ACL, backup, cross-node access, and retention before release.
- **Operational infrastructure:** existing database queue/scheduler and shared cache can support occurrence generation, closure, and rate limiting; target concurrency, scheduler ownership, and shared-cache deployment remain validation requirements.

## Open decisions for design review

| Decision | Recommended proposal | Impact if unresolved |
|---|---|---|
| Employee account invitation and linking | **Approved product decision:** every employee gets an individual account. Owner invites; existing verified accounts authenticate and accept; new accounts use invite-specific registration, verify email, then accept. Create membership role `employee` and active link atomically only after acceptance. | Required for employee self-service and must be designed without changing owner registration or exposing account existence. |
| Employee role scope | **Approved product decision:** support `owner` and `employee`; employee gets self-service only and no HR Core. Owners retain their existing role. | Incorrect role assignment could grant HR Core access or accidentally downgrade an owner. |
| Invitation mail delivery | Add a dedicated invitation outbox that references the invitation and delivery version; preserve the user-bound Phase 1 email outbox. Generate signed URLs at send time. | The existing outbox cannot safely represent a recipient without a `users` row; reusing it as-is would misattribute delivery. |
| Invitation expiry and resend limits | **Locked:** 72-hour expiry; at most 3 resend/reinvite intents per employee per rolling 24 hours; 60-second cooldown between any delivery intents. Database transaction and employee-row lock enforce the authoritative limits. | None; API/IP throttling is supplemental only. |
| Account linking cardinality | One employee has at most one active linked user; a user has at most one active employee link per tenant. Do not auto-link by email. | Prevents duplicate employee accounts and prevents a user from claiming someone else's HR record. |
| Owner who is also an employee | **Locked:** owner membership cannot link to or use employee self-service attendance in that tenant. | None. |
| Invitation address digest/key retention | **Locked:** versioned digest key; retain old key until no live invitation, deduplication reference, outbox event/job/lease/retry can require it. | Operational retention duration follows the longest relevant record/work lifetime. |
| Post-employment self-service history | **Locked:** no new clock-in; clock-out of an already-open record is allowed; own history/photos remain readable while account, membership, and link are active. | None for design; legal retention/erasure still gates production. |
| User account disabled state | Implemented foundation: `users.account_status` defaults/backfills to active; disable blocks login and token requests and revokes tokens while retaining memberships/links/history. | No Phase 1 response contract change; retained as an implementation regression gate. |
| Work-location timezone | Store an IANA timezone in attendance settings for each eligible work location; initialize from the current company timezone when configured. | Phase 2 work locations have no timezone, so local work date and shift boundaries are ambiguous at multi-timezone branches. |
| Shifts per local work date | **Locked:** at most one occurrence per employee per local shift-start `work_date`, enforced by unique `(tenant_id, employee_id, work_date)`. Overnight work remains on its shift-start date; breaks are within that occurrence; split shifts are excluded; overtime creates no occurrence. | None; occurrence identity, punch pairing, and recap date are fixed for MVP. |
| Selfie policy | Require a private selfie at both clock-in and clock-out; accept JPEG/PNG/WebP with a 5 MiB limit, matching the existing image upload ceiling. | Relaxing either requirement changes product evidence, API, storage, and privacy behavior. |
| GPS policy | Reject missing GPS, accuracy above tenant policy, stale client capture, and outside-radius punches without a reason. Authenticated eligible employees may clock in/out outside the radius with a reason; the server records the actual result and reason in the punch event. | Outside punches are accepted immediately, not subject to an approval workflow. |
| Flexible shift policy | Support optional earliest/latest start, core hours, required minutes, and a scheduled break; no ad-hoc start/end from the client. | More complex flex rules need a distinct policy and calculation contract. |
| DST resolution | Use the location's IANA timezone; advance a nonexistent scheduled local instant to the first valid instant and choose the earlier occurrence for repeated fall-back times. | Time calculations may vary between PHP/runtime rules if not fixed. |
| Public holidays/date exceptions | Keep holiday/calendar management out of Phase 3 unless approved; recurring weekly workdays otherwise remain scheduled on public holidays. Consider a minimal owner-managed date override before claiming absence recaps are holiday-aware. | Without a holiday/exception source, a normally scheduled employee may be counted absent on a holiday. |
| Correction requests | Store pending requests only; decision and record adjustment are deferred to Phase 4 approval design. | No correction can be applied until the reviewer, permissions, and immutable adjustment semantics are approved. |
| Evidence retention | Do not hard-delete or auto-purge attendance evidence until retention/legal requirements are approved; keep storage private and record upload metadata. | Selfies are sensitive biometric-adjacent data; production rollout requires a retention and erasure policy. |
| GPS accuracy/default windows | Keep as tenant policy fields with server-bounded values; pilot determines defaults. | Exact numbers are operational configuration, not schema/API architecture blockers. |

Invitation/account/lifecycle and shift-occurrence decisions above are locked. Remaining operational release gates (privacy retention, production storage, proxy/cache, and policy default tuning) are listed in the [final validation checklist](../development/phase-3-final-validation-checklist.md); they do not block starting implementation.
