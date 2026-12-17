# Proposed API v1 — Attendance

Status: partial implementation. Employee invitation/account-linking, Schedule & Shift Management, tenant default attendance configuration and fallback, employee clocking, the owner report of recorded clock-ins, and bounded recorded-clock-in summaries are implemented in the canonical OpenAPI contract. Absence recaps and correction workflows remain design-only.

Base path: `/api/v1`. Unless an operation returns binary image bytes, send and receive JSON. All examples use `Accept: application/json`.

## Authentication and authorization

- Every protected operation requires `Authorization: Bearer <Sanctum token>`, verified email, and `X-Tenant-ID` for a tenant where the user is a member.
- Attendance configuration reads/creation listed below also allow an active `hr` membership. Other management routes and detailed tenant-wide reports require an `owner` membership. Summary reports also allow an active `hr` membership.
- Employee invitation administration requires a verified `owner` membership.
- `/attendance/me/*`, clock commands, and subject photo access require a verified active account, active `employee` membership, and active tenant-scoped employee-user link. The server derives employee identity; no request body may select it. New attendance requires active employment, except clock-out of a previously open record. Photo access is limited to the subject employee while the membership/link remain active.
- The `employee` role grants only self-service attendance and current employee profile/link status. It never grants HR Core access. There is no HR/admin clock-in or clock-out on behalf of an employee.
- An `owner` membership cannot use employee self-service, even if the owner is also an HR employee. The owner can list recorded attendance in the selected tenant.
- Tenant selection does not authorize an arbitrary resource. Out-of-tenant resources return `404`; same-tenant photo access denied to another employee returns `403`.

## Endpoint catalog

The invitation lifecycle, current employee profile/link status, owner link revocation, location timezone settings, shift management, weekly schedules, tenant default configuration, employee schedule assignments, current attendance state, clock-in/out, own history, private photo access, owner recorded-clock-in report, and recorded-clock-in summaries are implemented. Corrections and absence recaps remain proposed and are not registered.

| Method | URI | Access | Purpose |
|---|---|---|---|
| `GET`, `POST` | `/attendance/employee-invitations` | Owner | Paginate invitation status or invite an HR Core employee |
| `GET` | `/attendance/employee-invitations/{invitation}` | Owner | Read invitation status and expiry |
| `POST` | `/attendance/employee-invitations/{invitation}/resend` | Owner | Rotate invitation version/expiry and enqueue delivery |
| `POST` | `/attendance/employee-invitations/{invitation}/cancel` | Owner | Cancel pending invitation and outstanding delivery |
| `POST` | `/attendance/employee-links/{link}/revoke` | Owner | Revoke employee link and tenant employee membership, preserving audit/history |
| `POST` | `/auth/employee-invitations/{invitation}/register` | Public | Create an unverified user for a valid invitation, without tenant access |
| `POST` | `/auth/employee-invitations/{invitation}/accept` | Verified authenticated user | Consume signed invitation capability; activate employee membership and account link |
| `GET` | `/attendance/me/profile` | Employee | Read allowlisted current employee profile |
| `GET` | `/attendance/me/account-link` | Employee | Read own account-link status; no other employee lookup |
| `GET`, `PUT` | `/attendance/settings` | Owner | Read or update tenant attendance rules |
| `GET`, `PUT` | `/attendance/locations/{workLocation}/settings` | Owner or HR | Set/read the location's IANA timezone |
| `GET`, `POST` | `/attendance/default-configurations` | Owner or HR | Read active/upcoming tenant defaults or append a new default version |
| `GET`, `POST` | `/attendance/shifts` | Owner or HR | List/create fixed or flexible shifts and break definitions |
| `GET`, `PATCH` | `/attendance/shifts/{shift}` | GET: owner or HR; PATCH: owner | Read/update/deactivate a shift; no hard delete |
| `GET`, `POST` | `/attendance/schedules` | Owner or HR | List/create seven-day weekly schedule definitions |
| `GET`, `PATCH` | `/attendance/schedules/{schedule}` | GET: owner or HR; PATCH: owner | Read/update/deactivate a schedule |
| `GET`, `POST` | `/attendance/employees/{employee}/schedule-assignments` | Owner or HR | List history or create an effective-dated schedule assignment |
| `POST` | `/attendance/employees/{employee}/work-location-assignments` | Owner or HR | Assign a configured attendance location while preserving organizational assignment fields |
| `GET` | `/attendance/me/today` | Linked employee | Current local occurrence and clock eligibility/state |
| `POST` | `/attendance/me/clock-in` | Linked employee | Submit online clock-in with location observation and selfie |
| `POST` | `/attendance/me/clock-out` | Linked employee | Submit online clock-out with location observation and selfie |
| `GET` | `/attendance/me/records` | Linked employee | Own paginated history |
| `GET` | `/attendance/records` | Owner or HR | Paginated report of recorded clock-ins in the selected tenant |
| `GET` | `/reports/attendance/daily`, `/reports/attendance/monthly` | Owner or HR | Bounded summaries of recorded clock-ins |
| `GET` | `/attendance/records/{record}/events/{event}/photo` | Owner or subject employee | Authorized private selfie download |
| — | `/attendance/me/records/{record}` and correction/absence-recap routes | Not registered | **Design only:** future read/report/approval scope |

No delete/approval, offline submission, attendance override, face-match, or liveness endpoint is proposed.

## Tenant default attendance configuration

`GET /attendance/default-configurations` returns the active and next upcoming
version for the selected tenant. `POST` appends a version that refers to an
existing same-tenant schedule and work location. Both require a verified active
`owner` or `hr` membership and the `X-Tenant-ID` header.

`POST /attendance/default-configurations` body:

```json
{
  "work_location_id": "<location UUID>",
  "work_schedule_id": "<schedule UUID>"
}
```

Neither `tenant_id`, actor identity, timezone, nor `effective_from` is accepted
in the request body. The server derives tenant and actor from authenticated
context, records the selected location's configured IANA timezone, and sets
the first version's effective date to the current date in that timezone. Later
versions take effect no earlier than the day after the latest version, using
the newly selected location's local timezone. The read response shape is:

```json
{
  "data": {
    "active": null,
    "upcoming": null,
    "next_effective_from": null
  }
}
```

Non-null `active` and `upcoming` entries have `id`, `effective_from`,
`company_timezone`, `work_location`, `work_schedule`, and `created_at`.
`work_location` is the standard work-location resource. `work_schedule`
contains its seven ISO weekdays (`day_of_week`, `is_working_day`, `shift_id`).
The create response is `201` with the same version resource under `data`.

The selected location must belong to the current tenant, be active, have
coordinates and a positive geofence radius, and have a valid attendance
timezone. The selected schedule must belong to the current tenant, be active,
define exactly seven weekdays, and use active same-tenant shifts for its
working days. Invalid or unavailable selections return `422`; out-of-tenant
resources return `422` with field validation errors. The version and audit event
are written atomically. Referenced locations, location timezones, schedules,
and shifts cannot be edited after being used by a default version; create new
resources and append a new version instead.

Default resolution never replaces the required active HR Core assignment. If
that assignment has a work location, it takes precedence over the company
default; the default location is used only when the assignment's location is
null. An effective employee-specific schedule takes precedence; the default
schedule is used only when no employee schedule assignment is effective.
Invalid explicit assignments block attendance rather than silently falling
back. Attendance records preserve the HR assignment and record the default
configuration version used for fallback. The version's effective date is evaluated in its recorded `company_timezone`.
The resolved work date and fixed shift boundaries use the selected attendance
location's timezone. Existing occurrence snapshots and clock-out behavior are
preserved.

The operation does not accept an idempotency key. On an uncertain POST result,
clients must refresh the configuration before retrying to avoid creating an
additional future version.

Schedule and location read/create endpoints use verified owner-or-HR tenant authorization and the HR Core rate limit. Updates to shifts, schedules, and work locations remain owner-only; location timezone configuration also permits HR. Location settings accept only `timezone`; shifts and schedules are tenant-scoped and do not expose tenant identifiers in resources. Schedule assignment creation accepts `work_schedule_id`, `effective_from`, and optional `effective_to`; employee identity comes from the authorized path and must belong to the selected tenant.

`POST /attendance/employees/{employee}/work-location-assignments` accepts
`work_location_id` and `effective_from` (`YYYY-MM-DD`). The employee must have
one effective HR assignment, and the selected same-tenant location must be
active with coordinates, a positive geofence radius, and valid attendance
timezone. The backend creates a new effective-dated assignment retaining the
existing department, position, and manager; the normal HR assignment history
and validation rules apply. The response is `201` with the assignment resource
and `Cache-Control: private, no-store`. Cross-tenant or unavailable locations
return `404`, invalid configuration or assignment dates return `422`, and
other roles are forbidden.

## Proposed additional employee attendance locations — not implemented

This section is a draft for review, not a registered API or a change to the
canonical OpenAPI specification. It must not be used by a production client
until the unresolved decisions, implementation, migration, and tests are
complete. The existing `POST .../work-location-assignments` above continues
to **replace the location in the HR assignment**; its behavior must not be
repurposed.

### Agreed business behavior

- Additional attendance-location assignments are separate from the primary
  HR assignment; adding one does not replace the primary location, department,
  position, or manager. The existing requirement for an effective HR assignment
  remains. The primary HR location and eligible additional locations are
  candidates; invalid primary configuration must not silently fall back.
- A location must belong to the selected tenant and be active and configured
  for attendance, including its geofence and IANA timezone. Each assignment
  has an inclusive start date and optional inclusive end date. Its dates are
  calendar dates in that location's timezone, evaluated using server time.
- At clock-in the server matches the submitted GPS observation to eligible
  geofences. If more than one matches, it rejects the command rather than
  choosing one. The client does not select or submit a location ID. The
  matched clock-in location supplies the timezone for schedule and shift-start
  work-date resolution; the existing overnight and server-time rules still
  apply.
- Clock-out may occur at any eligible active assigned location, not only the
  clock-in location. It still completes the existing open occurrence, retaining
  the clock-in timezone, work date and schedule snapshot. Overlapping matches
  at clock-out are rejected. An expired assignment or disabled location is
  not eligible for clock-out.
- Deletion is archival/deactivation, never hard deletion. Deactivation is
  rejected while the employee has an open attendance occurrence. Attendance
  records, events, and assignment history must remain auditable.
- New assignments cannot start before today in the location's timezone.
  Intervals for the same additional location cannot overlap. Only assignments
  that have not yet started may be edited. A location's geofence and timezone
  are locked while it is assigned.
- The existing `(tenant_id, employee_id, work_date)` uniqueness and lack of
  split shifts remain unchanged. The start and end of configured shift
  intervals are compared in UTC under a transaction to reject overlap, even
  across different local work dates. Overnight shifts retain their start date.
  Overtime remains attached to the original occurrence.
- A flexible shift requires configured earliest start, scheduled start,
  scheduled end, and latest end on the same local day, in that order; overlap
  uses scheduled start/end. Existing flexible shifts retain single-location
  behavior but cannot use multi-location until the new bounds exist. A
  historical flexible occurrence without a verifiable interval blocks a new
  multi-location occurrence for that employee until it is verified. The
  verification mechanism is not yet implemented.
- Before GPS identifies a location, `/attendance/me/today` must not claim a
  specific candidate schedule or location for multi-location attendance.

### Proposed management API

All paths below are under `/api/v1` and are **not implemented**. They require
Sanctum authentication, an active verified account, an authorized owner or HR
membership in the selected tenant, `X-Tenant-ID`, and the existing HR Core
rate limit. Responses are `Cache-Control: private, no-store`; employee and
location IDs are scoped to that tenant. The employee role cannot use these
management routes. No tenant or employee ID is accepted in a body.

| Method | Proposed URI | Purpose |
|---|---|---|
| `GET` | `/attendance/employees/{employee}/additional-location-assignments` | Paginated assignment history; does not include the primary HR assignment |
| `POST` | `/attendance/employees/{employee}/additional-location-assignments` | Create an additional location assignment |
| `GET` | `/attendance/employees/{employee}/additional-location-assignments/{assignment}` | Read an assignment |
| `PATCH` | `/attendance/employees/{employee}/additional-location-assignments/{assignment}` | Change the permitted assignment period; historical safeguards remain to be decided below |
| `POST` | `/attendance/employees/{employee}/additional-location-assignments/{assignment}/archive` | Archive an assignment, subject to the open-occurrence guard |

`GET` collection accepts `page` and `per_page` (1–100, default 20), returning
the Laravel `{data, links, meta}` pagination envelope. Detail, creation,
update and archive return `{ "data": { ... } }`; creation returns `201` and
the others `200`. The primary location must be obtained from the existing HR
profile/assignment API, not inferred from this collection.

Proposed creation body:

```json
{
  "work_location_id": "<location UUID>",
  "effective_from": "2027-01-01",
  "effective_to": null
}
```

An illustrative resource, with placeholder identifiers:

```json
{
  "data": {
    "id": "<assignment UUID>",
    "employee_id": "<employee UUID>",
    "work_location": {
      "id": "<location UUID>",
      "name": "Example location",
      "address": null,
      "geofence_radius_meters": 100,
      "timezone": "Asia/Jakarta",
      "is_active": true
    },
    "effective_from": "2027-01-01",
    "effective_to": null,
    "archived_at": null
  }
}
```

`archived_at` is a server-generated UTC timestamp or `null`; it is not an
attendance-eligibility guarantee. The location fields describe the location,
while assignment dates and archival state describe the assignment. The client
must not infer clock eligibility from this resource. A proposed PATCH accepts
`effective_from` and/or `effective_to` only; changing a location requires a
separate assignment. An archive request has no JSON fields. Editing or
archiving must never erase the assignment or rewrite historical attendance.

Missing/invalid authentication returns `401`, unauthorized membership `403`,
and resources outside the selected tenant or not belonging to that employee
return `404`. Invalid fields or location configuration use the Laravel `422`
`message`/`errors` envelope. A proposed `409` with code
`OPEN_OCCURRENCE_EXISTS` rejects archival during an open occurrence. No success
is returned when validation or persistence fails.

Creation, update, and archival must validate tenant ownership server-side,
write an audit event atomically, and serialize against relevant attendance
commands and concurrent assignment changes. On a timeout or unknown result,
the client must refresh server state before retrying; idempotency for these
management commands remains undecided. The API must not expose raw GPS,
selfies, storage paths, or tenant IDs in these resources.

### Attendance engine and migration dependencies

This proposal changes clocking behavior; management endpoints alone do not
enable it. Clock-in/out retain the existing authenticated employee identity,
multipart observation and selfie, idempotency key, server timestamps, and
authorization rules. A proposed `422 AMBIGUOUS_ATTENDANCE_LOCATION` reports
more than one matching eligible clock-in geofence; no event or occurrence is
created. No matching geofence must not produce a successful clock-in.

An additive migration and transactional engine changes are required: retain
tenant-aware references to the employee and each allowed location, preserve the
primary HR assignment independently from the actual clock-in location, and
record the actual clock-out location plus the geofence evidence/snapshot for
each event. Existing records, old clock-out snapshots, unique occurrence
constraints, idempotent retries, overnight shifts and private photos must keep
their established behavior. The current record foreign key binds
`employee_assignment_id` to `work_location_id`; it cannot represent an
additional clock-in location as-is. The database design, backfill, safe
rollback and concurrent migration strategy require review before deployment.
The additive `employee_attendance_location_assignments` table migration has
been applied to the local MySQL database, but does not change clocking.
An internal service now creates, edits and archives
additional assignments transactionally, validates local dates and overlaps,
and writes audit events. It refuses archival while an occurrence is open.
Current or future additional assignments also protect their location's
geofence and timezone against changes. These internal operations are not
exposed as API endpoints, do not grant attendance eligibility, and must not be
used as a production integration. The session-based employee profile can create
and archive experimental records only in `local` and `testing` environments.
The record/event, flexible-shift, and engine
changes are not implemented.

### Decisions required before implementation

- Define management-command idempotency and retention; list ordering and any
  filters; and stable error codes for overlaps, invalid location configuration,
  and assignment state conflicts.
- Specify the authorized historical-flexible-interval verification workflow
  and how evidence is retained; no verification or bypass API is currently
  available.
- Specify the API response shape for the indeterminate `/today` state and how
  to distinguish it from existing eligibility reasons without breaking clients.
- Specify how to lock and compare intervals across schedule changes and
  concurrent commands, including historical records without sufficient data.
  Preserve existing occurrences and their original snapshots.

Required acceptance tests include owner/HR authorization, employee denial and
cross-tenant isolation; period boundaries in different timezones; overlapping
geofences; valid and invalid GPS; overnight shifts; clock-out at another
location; archival with an open occurrence; races with clocking and
configuration changes; idempotent retries; old-record compatibility and
migration rollback safety. End-to-end tests must confirm the actual backend
behavior before this draft is promoted to the canonical contract.

### Schedule resolution service boundary

`ScheduleResolutionService` is an internal service, not an employee-facing API. It derives the employee from the authenticated user, active selected-tenant employee membership, and active account link; then resolves the effective HR assignment and active work location, IANA timezone, local `work_date`/ISO weekday, effective schedule assignment, and active shift. Fixed shifts return UTC scheduled instants resolved from local wall time; flexible shifts return their configuration without inventing a punch time. Overnight end instants use the next local date while retaining the shift-start `work_date`. Clock-in additionally evaluates the previous local date to support an overnight shift that began yesterday; clock-out always uses the existing open occurrence.

The resolver itself evaluates the local date containing the supplied instant and does not create an occurrence. `AttendanceCommandService` owns previous-date overnight candidate selection and transactionally materializes an eligible occurrence only during clock-in.

### Occurrence resolution contract

An attendance record is also the immutable ID of its one scheduled shift occurrence. The database enforces at most one row for `(tenant_id, employee_id, work_date)`, where `work_date` is the effective work location's local date on which the selected shift starts. The server derives an occurrence from the effective HR assignment, effective schedule assignment, schedule day/shift, location timezone, and tenant policy. Employees cannot create an occurrence or submit `employee_id`, `occurrence_id`, `attendance_record_id`, shift, or location in a request; there is no employee occurrence-creation endpoint.

Clock-in resolves the one eligible occurrence from the server clock and schedule window, creating/materializing it transactionally only if the schedule says the employee works that local date. No effective schedule/working shift means no occurrence and a `422 NOT_SCHEDULED`. The `(tenant_id, employee_id, work_date)` unique constraint and employee/occurrence row locks serialize concurrent occurrence creation; a losing request reloads the winning occurrence. An exact idempotent retry returns its original result; a distinct command after clock-in cannot create another occurrence or clock-in event.

Clock-out selects the authenticated employee's sole existing `clocked_in` occurrence and attaches to that same record. It does not derive a new occurrence from the current date and the client cannot choose a record ID. Thus an overnight clock-out on the next local calendar date completes the occurrence whose `work_date` is the shift-start date. If there is no open occurrence, the implementation returns `409 NOT_CLOCKED_IN`; inconsistent data with multiple open rows fails closed with `409 AMBIGUOUS_OPEN_OCCURRENCE`. Scheduled breaks remain within that occurrence. Split shifts on one local work date are unsupported; overtime does not create another occurrence.

### Permission matrix

| Route family | Owner | Employee | Invitee before acceptance |
|---|---|---|---|
| HR Core and attendance configuration | Allowed in selected tenant | Denied | Denied |
| Invitation create/list/status/resend/cancel | Allowed in selected tenant | Denied | Denied |
| Detailed tenant reports | Allowed | Denied | Denied |
| Employee profile/link status | Denied on employee-self routes | Own record only | Denied |
| Clock-in/out | Denied on employee-self routes | Own only; active employee for new attendance; may clock out existing open record | Denied |
| Own history/photo/correction | Owner report permissions only | Own only while account, membership, and link remain active | Denied |
| Invitation acceptance | Cannot accept to employee-self role | Not applicable | Valid verified account only |

Attendance summary reports are also available to an active HR membership;
other attendance management and detailed reports remain owner-only.

Invitation create/list/status/resend/cancel operations under `/attendance` are tenant-scoped to the owner's selected tenant. The registration route is invitation-specific: it derives email from the invitation and never calls public owner registration. It returns the same generic `202` response for an unknown, existing, disabled, expired, cancelled, or invalid invitation and does not report account existence. If a matching account is unverified, the existing Phase 1 email verification flow must complete before acceptance; disabled accounts cannot accept. Invitation email links are short-lived signed capabilities; the app must not log or persist the signature outside secure transient handling.

Link revocation is an implemented tenant-scoped owner operation; link list/detail remain design-only. Revocation closes the active link and marks the employee membership `revoked` in the same transaction, immediately blocking tenant resolution/authorization while retaining the membership row for historical foreign-key integrity. It does not delete the user, employee, attendance, or historical link record and does not revoke the user's tokens for other tenants. Owners cannot use this endpoint to downgrade or revoke their own owner membership. A future valid invitation may reactivate a revoked non-owner membership after email verification and uniqueness checks.

Invitation acceptance at `/auth/employee-invitations/{invitation}/accept` requires `Authorization`, verified email, active account, and `invitation_token` (the signed capability) in the JSON body. It does **not** require `X-Tenant-ID`: before acceptance there is no membership to authorize that header. The endpoint validates the capability and derives a single-operation tenant scope from the invitation; it cannot call general tenant APIs. Existing users must authenticate to the account whose normalized verified email matches the invitation destination. New users register with the invitation email, verify it using the Phase 1 flow, sign in, and then accept. A valid acceptance consumes the invitation and creates/activates the `employee` membership plus employee link atomically. No membership or attendance access exists before that transaction. The accepted invitation resource is returned in `data`; an exact retry by the same claimant returns `200` without repeating writes while the membership/link are still active. A different claimant or revoked access receives `409` and replay never restores access.

An invitation expires 72 hours after delivery intent. Resend/reinvite is limited to 3 per tenant+employee in a rolling 24-hour window; all delivery intents have a 60-second cooldown. The quota is enforced under a database employee-row lock across invitation IDs, users, owners, and IPs; IP/owner throttles are supplemental. Cooldown/quota failures return `429` with `Retry-After`. A duplicate pending invitation or resend of an expired invitation returns `409` (create a new invitation for the latter). Employee email changes invalidate pending invitations; the owner must invite the current HR Core email. Invitation capabilities bind purpose, invitation ID, tenant ID, token version, UTC expiry, and signing-key version. Resend rotates both invitation token version and capability; old keys remain until no live invitation, dedupe, or outbox work references them. Responses never expose raw email, account existence, signature, or key material.

## Shared query parameters

Proposed history and owner-list query conventions include:

- `page`: positive integer, default `1`.
- `per_page`: integer `1..100`, default `20`.
- `from`, `to`: inclusive ISO `YYYY-MM-DD` dates in the selected attendance location's local calendar. Require `from <= to`; bound range (proposed maximum 93 days for detail lists).
- `status`: an allowlisted attendance processing state.
- Owner-only list may additionally filter `employee_id`, `work_location_id`, and `status`.
- `sort` and `direction`: allowlisted only; default `work_date desc`, then employee number/ID for stable order.

Implemented shift/schedule collections accept `page`, `per_page`, `search`, and `is_active`; schedule-assignment history accepts `page` and `per_page`.
Owner and HR may read `/attendance/settings`. Reading creates the default policy
when no policy exists; updating remains owner-only.

The implemented recorded-clock-in summaries require `date=YYYY-MM-DD` for
`/reports/attendance/daily` or `month=YYYY-MM` for
`/reports/attendance/monthly`. They use each record's location-local work
date, return bounded totals, and do not infer absences. No unbounded export is included.

The implemented owner and HR report requires `from` and `to` inclusive, spanning at
most 93 calendar days. It accepts `employee_id`, `work_location_id`, `status`,
`page`, and `per_page` (1–100, default 20), and sorts by work date descending,
then employee ID and record ID ascending. Dates are the recorded location's
local work dates; overnight shifts retain their start date. Only records with
a recorded clock-in appear. An empty result does not mean an employee was
absent, and no absence, leave, holiday, or missing-clock-out inference is made.
The response omits selfie, coordinates, and rule snapshots; names reflect current
employee, location, and shift data rather than historical name snapshots.
The employee number is also current data, not a historical snapshot.
Responses are private and no-store.

## Tenant policy request

`PUT /attendance/settings`:

```json
{
  "max_gps_accuracy_meters": 50,
  "capture_freshness_seconds": 120,
  "early_clock_in_minutes": 60,
  "late_clock_in_cutoff_minutes": 240,
  "missing_clock_out_grace_minutes": 120,
  "selfie_max_bytes": 5242880
}
```

All values are server-bounded. This example's thresholds are initial proposals and require pilot confirmation. The response is `{ "data": { ...settings... } }`; it does not include tenant IDs or secrets.

`PUT /attendance/locations/{workLocation}/settings`:

```json
{
  "timezone": "Asia/Jakarta"
}
```

The location's center and geofence radius remain authoritative in Phase 2 `work_locations`. A location lacking valid coordinates/radius, active status, or a valid timezone cannot be scheduled for attendance.

## Shift and schedule requests

Fixed shift example:

```json
{
  "code": "DAY-A",
  "name": "Day shift",
  "kind": "fixed",
  "start_time": "09:00",
  "end_time": "17:00",
  "ends_next_day": false,
  "late_grace_minutes": 5,
  "early_departure_grace_minutes": 5,
  "breaks": [
    { "start_offset_minutes": 240, "end_offset_minutes": 285, "is_paid": false }
  ]
}
```

Overnight shifts set `ends_next_day: true`. Break offsets are minutes from shift start and may cross midnight. Flexible shifts instead provide `earliest_start_time`, `latest_start_time`, `core_start_time`, `core_end_time`, `required_work_minutes`, and valid breaks; fixed start/end fields are forbidden for flexible shifts. Tenant policy controls the earliest permitted punch and the final late-clock-in cutoff.

Schedule example:

```json
{
  "code": "WEEKDAY",
  "name": "Weekday schedule",
  "days": [
    { "day_of_week": 1, "is_working_day": true, "shift_id": "UUID" },
    { "day_of_week": 2, "is_working_day": true, "shift_id": "UUID" },
    { "day_of_week": 3, "is_working_day": true, "shift_id": "UUID" },
    { "day_of_week": 4, "is_working_day": true, "shift_id": "UUID" },
    { "day_of_week": 5, "is_working_day": true, "shift_id": "UUID" },
    { "day_of_week": 6, "is_working_day": false, "shift_id": null },
    { "day_of_week": 7, "is_working_day": false, "shift_id": null }
  ]
}
```

Day numbering is ISO weekday (`1=Monday`, `7=Sunday`). The server validates exactly seven distinct days, same-tenant active shift IDs, and working/nonworking consistency.

Schedule assignment example:

```json
{
  "work_schedule_id": "UUID",
  "effective_from": "2026-12-01",
  "effective_to": null
}
```

Assignments are immutable historical intervals. Overlapping ranges for an employee are rejected; a transfer closes the prior interval before inserting the new one. `employee_id` in this owner management route must be within the selected tenant.

Owner invitation example:

```json
{
  "employee_id": "UUID"
}
```

The server reads the current email from the tenant-scoped HR Core employee record; no recipient email is accepted from the owner. It returns `202` with an invitation resource containing ID, state, expiry, and non-sensitive employee reference, never a token or signed URL.

Invitation-specific registration:

```json
{
  "name": "Ayu Pratama",
  "password": "user-supplied-secret",
  "password_confirmation": "user-supplied-secret",
  "invitation_token": {
    "expires": 1796083200,
    "token_version": 1,
    "signing_key_version": 1,
    "signature": "64-character-hex-signature"
  }
}
```

Email is derived from the pending invitation, not accepted from the request. The signed invitation capability is required so possession of the invitation UUID alone cannot start onboarding. A new user is created unverified with no tenant membership. A duplicate/known account receives the same generic `202`; it is not changed, linked, or disclosed by this operation.

Acceptance:

```json
{
  "invitation_token": {
    "expires": 1796083200,
    "token_version": 1,
    "signing_key_version": 1,
    "signature": "64-character-hex-signature"
  }
}
```

The email universal link carries the signed acceptance URI; Flutter extracts `expires`, `token_version`, `signing_key_version`, and `signature`, then posts those fields to the API. The server verifies the canonical route signature, invitation ID/tenant/version/key version, expiry, pending state, exact normalized email match against the employee and authenticated verified account, employee active status, invitation-derived one-operation tenant scope (no `X-Tenant-ID` required), and link uniqueness. A row-locked transaction consumes the invitation and activates role `employee` membership plus link. A retry by the same claimant is idempotent only while the link and membership are active; a different claimant gets a non-disclosing `409`, while invalid/expired/cancelled capabilities receive their documented non-disclosing failure. No replay creates or restores access. Do not log or persist the capability.

Resend rotates token version and expiry and invalidates prior links. Cancellation is terminal for that invitation. Reinvite after expiry/cancellation creates a new invitation and counts toward the employee-scoped resend quota. Owner/tenant and source-IP throttles supplement, but never replace, the authoritative per-employee quota.

Current employee profile is an allowlisted HR Core projection, not a generic employee resource. Its implemented response contains only `id`, `employee_number`, `display_name`, `status`, and `join_date`. Account-link status exposes only the authenticated user's own `status` and `effective_from`; neither endpoint accepts employee/user IDs. The implemented owner link-revocation request is `{"reason":"..."}` and returns only link ID, employee ID, status, effective dates, and revocation timestamp.

## Clock command request

`POST /attendance/me/clock-in` and `/clock-out` require:

- `Authorization`, `X-Tenant-ID`, `Accept: application/json`.
- Required `Idempotency-Key`: bounded printable opaque value (1–128 chars).
- `multipart/form-data` fields: `latitude` (−90..90), `longitude` (−180..180), `accuracy_meters` (finite positive number), `captured_at` (RFC 3339 instant), optional `device_id` (random app installation identifier, treated as untrusted), optional `is_mock_location` (untrusted boolean risk signal), and `selfie` (JPEG/PNG/WebP, up to 5 MiB).
- `outside_geofence_reason` is a string of at most 1000 characters, required and nonblank when the server calculates that the submitted GPS point is outside the applicable geofence. Without it, the command returns `422 OUTSIDE_GEOFENCE`; a new command with a reason may then be submitted. Successful outside punches are accepted immediately and record the reason and `outside` result in the immutable event. GPS accuracy, capture freshness, selfie and eligibility rules remain enforced. The reason is part of the idempotency fingerprint.
- No employee ID, tenant ID, location ID, shift ID, official clock timestamp, work duration, geofence result, or late/early value.

Example request (photo omitted):

```json
{
  "latitude": -6.2000000,
  "longitude": 106.8166667,
  "accuracy_meters": 12.5,
  "captured_at": "2026-12-01T01:00:02Z",
  "device_id": "app-installation-uuid",
  "is_mock_location": false
}
```

Successful response: clock-in returns `201` on its first accepted transition (`200` for an exact retry); clock-out updates the existing occurrence and returns `200`, including for an exact retry.

```json
{
  "data": {
    "id": "attendance-record-uuid",
    "work_date": "2026-12-01",
    "timezone": "Asia/Jakarta",
    "status": "clocked_in",
    "clocked_in_at": "2026-12-01T01:00:03.123456Z",
    "clocked_out_at": null,
    "arrival_status": "on_time",
    "late_minutes": 0,
    "location_validation": {
      "result": "inside",
      "distance_meters": 14
    },
    "selfie": {
      "available": true,
      "event_id": "attendance-event-uuid",
      "download_url": "https://absensi.test/api/v1/attendance/records/attendance-record-uuid/events/attendance-event-uuid/photo"
    }
  }
}
```

`data.id` is both the attendance record ID and the stable occurrence ID. An exact retry may return `200`; first acceptance returns `201`. No clock command accepts an occurrence or employee ID in its body or query parameters. Clock-out response keeps the same `data.id` and original `work_date`, with `status: completed`, server `clocked_out_at`, departure outcome, `worked_minutes`, and `unpaid_break_minutes`, even when `clocked_out_at` is on the next local calendar date for an overnight shift.

Example overnight clock-out response (same occurrence ID as the clock-in response above):

```json
{
  "data": {
    "id": "attendance-record-uuid",
    "work_date": "2026-12-01",
    "timezone": "Asia/Jakarta",
    "status": "completed",
    "clocked_in_at": "2026-12-01T14:00:03.123456Z",
    "clocked_out_at": "2026-12-02T01:00:04.123456Z",
    "worked_minutes": 615,
    "unpaid_break_minutes": 45
  }
}
```

Do not return raw image bytes, storage path, client-supplied device ID, internal tenant ID, or an unapproved face/liveness result. Overnight worked duration is calculated once from the UTC instants and clipped break overlaps; it is not split into a second occurrence or counted twice.

## Current-day, history, recap, correction schemas

`GET /attendance/me/today` returns the employee's open materialized occurrence first (including an overnight occurrence started on the prior local date). Otherwise it reports the server-resolved schedule candidate/eligibility; if no row has yet been materialized, `occurrence` is null and no occurrence ID is exposed, but `candidate_work_date` and `timezone` identify the shift-start date in the effective location. It returns `can_clock_in`/`can_clock_out` plus a stable reason (`not_scheduled`, `outside_window`, `already_clocked_in`, `completed`, `location_not_configured`, `not_eligible`). It is read-only and never creates an occurrence. It returns the occurrence/record ID and shift-start `work_date` when a row exists, never another employee.

Employee history uses the existing Laravel pagination shape `{data, links, meta}` with an explicit resource allowlist. A record resource includes record ID, local work date/timezone, schedule and location display identifiers, processing and arrival/departure states, server punch timestamps, calculated minute values, selfie availability, and a private authorized download route. The latest accepted punch's geofence result and distance are returned to the subject; raw latitude/longitude and storage paths are omitted. Every successful photo download is recorded in the append-only `attendance_photo_access_events` audit table.

The following correction request is a **design-only example**; no correction
endpoint is registered:

```json
{
  "reason": "The app could not submit my clock-out before the connection dropped.",
  "proposed_clock_in_at": null,
  "proposed_clock_out_at": "2026-12-01T09:10:00Z"
}
```

The proposed response would be `201` with a pending request resource. Proposed times are claims, not accepted attendance. There is no implemented correction submission or approve/reject/apply operation.

The broader proposed daily and per-employee monthly recaps are not implemented.
The existing summaries count recorded clock-ins, current clocked-in/completed
states, late arrivals, and recorded worked minutes; they do not infer absence,
holidays, or leave. See [reports](README.md#reports-and-operational-notifications).

## Error behavior

Retain Laravel `422` validation envelope (`message`, `errors`) for malformed fields. New domain failures should include an additive stable `code` alongside `message`, not leak internals:

```json
{
  "message": "The employee is outside the configured work-location geofence.",
  "code": "OUTSIDE_GEOFENCE"
}
```

| HTTP | Implemented and designed cases |
|---:|---|
| `400` | Missing/malformed `X-Tenant-ID` as in the existing contract |
| `401` | Missing/expired bearer token |
| `403` | Unverified account, or authenticated member lacks required owner/link scope |
| `404` | Tenant/resource/employee link not available in selected tenant |
| `409` | Invalid attendance state, overlapping/conflicting schedule/link, closed occurrence, or idempotency key reused with changed payload |
| `413` | Request/selfie exceeds configured body limit |
| `415` | Unsupported content type when enforced at the request boundary |
| `422` | Field validation, inactive employee/location, no schedule, outside allowed clock window, poor GPS accuracy, stale capture, outside geofence, invalid image |
| `429` | Rate limit exceeded; return `Retry-After` where available |
| `500` | Unexpected failure, with production debug disabled |

Authenticated acceptance and owner invitation-management failures use non-disclosing stable codes: `INVITATION_INVALID`, `INVITATION_EXPIRED`, `INVITATION_ALREADY_USED`, `INVITATION_CANCELLED`, `INVITATION_EMAIL_MISMATCH`, `INVITATION_RESEND_LIMIT`, `INVITATION_RESEND_COOLDOWN`, `EMPLOYEE_NOT_ACTIVE`, `EMPLOYEE_ACCOUNT_ALREADY_LINKED`, `EMPLOYEE_MEMBERSHIP_REQUIRED`, and `EMPLOYEE_NOT_LINKED`. Public registration always returns the generic `202` regardless of those invitation/account states. Do not expose whether another account exists or which tenant contains it. Disabled accounts receive the existing generic unauthenticated response.

| Condition | HTTP | Stable code/behavior |
|---|---:|---|
| Invalid, expired, cancelled, email-mismatched invitation or inactive employee on acceptance | `422` | Corresponding `INVITATION_*` / `EMPLOYEE_NOT_ACTIVE`; generic detail |
| Invitation already accepted/replayed; duplicate pending invitation; resend of an expired invitation; active account link conflict | `409` | `INVITATION_ALREADY_USED`, `INVITATION_EXPIRED`, `EMPLOYEE_ACCOUNT_ALREADY_LINKED`, or generic `CONFLICT` |
| Resend quota or cooldown exceeded | `429` | `INVITATION_RESEND_LIMIT` or `INVITATION_RESEND_COOLDOWN`; include `Retry-After` |
| Missing employee membership or revoked/not-linked self-service identity | `403` / `404` | `EMPLOYEE_MEMBERSHIP_REQUIRED` / `EMPLOYEE_NOT_LINKED`; conceal cross-tenant resource existence |
| Disabled or unauthenticated account | `401` | Existing generic unauthenticated response |
| Public invite-registration attempt | `202` | Same generic message for unknown, existing, disabled, expired, cancelled, and invalid invitation states; request-shape validation may return `422` |

Implemented attendance command codes include `NOT_SCHEDULED` (`422`), `EMPLOYEE_NOT_ACTIVE` (`403`), `EMPLOYEE_LINK_NOT_EFFECTIVE` (`403`), `LOCATION_NOT_CONFIGURED` (`422`), `INVALID_COORDINATES` (`422`), `GPS_ACCURACY_TOO_LOW` (`422`), `OUTSIDE_GEOFENCE` (`422`), `STALE_CAPTURE` (`422`), `INVALID_CAPTURE_TIME` (`422`), `INVALID_SELFIE` (`422`), `INVALID_IDEMPOTENCY_KEY` (`422`), `IDEMPOTENCY_KEY_REUSED` (`409`), `OCCURRENCE_ALREADY_EXISTS`/`OPEN_OCCURRENCE_EXISTS` (`409`), `NOT_CLOCKED_IN`/`AMBIGUOUS_OPEN_OCCURRENCE` (`409`), and `ATTENDANCE_WINDOW_CLOSED` (`409`). Errors expose a stable code and client-safe message without internal exception details.

## Idempotency and rate limits

- All clock commands require an idempotency key. Fingerprint includes canonical command fields and the server-computed uploaded-file digest. Exact retry returns the original record/event response, not a second punch.
- Reusing a key with changed command or payload returns `409`. Idempotency retention and response-body minimization must be approved.
- Configured self-service limit: 60/minute per authenticated user/IP; clock command: 6/minute per authenticated user/tenant and 20/minute/IP; selfie upload/download: 5/minute per authenticated user/tenant and 10/minute/IP. Invitation requests also enforce at most 3 resend/reinvite intents per tenant+employee in a rolling 24-hour window and a 60-second cooldown between all delivery intents, with `429` and `Retry-After`.
- Rate limiters require a shared cache on multiple instances and trustworthy source IP configuration. Tune thresholds during pilot.

## Implemented rate limits

- Registration: 5 requests/minute per source-IP/invitation capability and 30/minute per IP.
- Acceptance: 10/minute per authenticated user and 30/minute per IP.
- Invitation management: 30/minute per owner/tenant and 60/minute per IP, in addition to the HR Core limiter.
- Employee identity reads: 60/minute per authenticated user/IP.
- Attendance clock commands: 6/minute per authenticated user/tenant and 20/minute per IP; selfie uploads/downloads: 5/minute per authenticated user/tenant and 10/minute per IP.
- The database-enforced employee resend/reinvite limit (3 per rolling 24 hours, 60-second cooldown between all delivery intents) is authoritative and independent of these IP/user throttles.

## OpenAPI

The [canonical OpenAPI contract](openapi.yaml) includes implemented invitation/account-linking, schedule-management, attendance clocking, history, the owner recorded-clock-in report, summaries, and private photo operations. The broader [Phase 3 proposal](openapi-phase-3-proposal.yaml) is historical design material and also describes unimplemented absence recaps and corrections.
