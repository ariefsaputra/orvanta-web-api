# ORVANTA API documentation

This is the official API v1 reference, based on registered Laravel routes,
controllers, Form Requests, middleware, resources, services, and feature tests.
It documents the platform foundation and implemented HR Core, attendance,
leave, initial overtime, minimal payslips, reporting, and operational notifications.

## Base URL and version

- Local development origin: `http://absensi.test`
- JSON API base path: `/api/v1`
- Send `Accept: application/json` on API requests. JSON request bodies also require `Content-Type: application/json`.
- Replace the local origin with the deployment-approved HTTPS origin. No staging or production base URL is defined in this repository.
- API version: `v1` (see the OpenAPI document for its current version).

## Endpoint groups

| Group | Paths |
|---|---|
| Authentication | `/auth/register`, `/auth/login`, `/auth/email/verification-notification`, `/auth/logout`, `/auth/me` |
| Tenant context | `/tenants`, `/tenants/current` |
| Company profile | `/company-profile`, `/company-profile/logo` |
| Organization | `/departments`, `/departments/{department}`, `/positions`, `/positions/{position}`, `/work-locations`, `/work-locations/{workLocation}` |
| Employee | `/employees`, `/employees/{employee}`, and nested status, photo, assignment, contract, document, and import endpoints |
| Attendance reports | `/attendance/records` (owner and HR, recorded clock-ins only) |
| Reports | `/reports/employees/active`, `/reports/attendance/daily`, `/reports/attendance/monthly`, `/reports/leave`, `/reports/payslips` (owner and HR summaries) |
| Notifications | `/notifications`, `/notifications/{notification}/read`, `/notifications/delivery-issues` |
| Leave | `/leave/types`, `/leave/approval-workflow`, `/leave/requests`, `/leave/me/requests`, and balance endpoints |
| Overtime | `/overtime/approval-workflow`, `/overtime/requests`, `/overtime/me/requests`, and request decision/cancellation endpoints; owner and HR request reads include current employee identity and are private, no-store |
| Payroll | Owner and HR: payslip list; owner: payroll management, payslip detail and PDF; employee: `/payroll/me/payslips` |
| Email verification | Signed browser flow at `/email/verify/{id}/{hash}` |
| System | `/up` health check |

See the complete Phase 2 method/path table in [the HR Core API reference](v1-hr-core.md). Framework utility routes, the landing page, and generic storage endpoints are not API v1 contracts.

## Start here

- [OpenAPI 3.1 specification](openapi.yaml)
- [Authentication endpoints and Flutter client reference](v1-authentication.md)
- [HR Core endpoints, tenant authorization, filters, and private files](v1-hr-core.md)
- [Attendance and employee invitation reference](v1-attendance.md)
- [Draft additional attendance-location assignments](v1-attendance.md#proposed-additional-employee-attendance-locations--not-implemented) (not implemented)
- [Email verification web flow](email-verification.md)
- [Tenant endpoints and isolation behavior](tenant.md)
- [Health endpoint](system.md)
- [Common response schemas](common-responses.md)
- [Error handling](error-handling.md)
- [Rate limiting](rate-limiting.md)
- [HTTP examples](examples/authentication.http) and [verification examples](examples/email-verification.http)

## Mobile integration guide

This guide describes the existing backend for a future Flutter client; it does
not implement a mobile app. [OpenAPI](openapi.yaml) is the authoritative
machine-readable contract. Its document version `1.12.0` is separate from the
URL version `/api/v1`. The Phase 3 proposal is historical design material, not
an alternative contract for generating clients.

### Connection and session

1. Configure the origin per environment. `http://absensi.test` is the documented
   local development origin, not a production URL; an emulator or physical device
   must be able to resolve and reach the chosen development host. Use the
   deployment-approved HTTPS origin for production.
2. Send `Accept: application/json`. Use `Content-Type: application/json` for
   JSON bodies; let the HTTP client set the multipart boundary for uploads.
3. For owner registration, submit `POST /api/v1/auth/register`. A generic
   `202` does not provide a token or confirm delivery. Open the emailed
   verification link in a browser: confirmation is an HTML form with CSRF
   protection, not a JSON API. Then sign in.
4. For an employee invitation, use the invitation registration and acceptance
   flow in [the attendance reference](v1-attendance.md). Acceptance requires a
   verified, authenticated matching account and the invitation capability, but
   not `X-Tenant-ID`. Do not log or persist the capability.
5. `POST /api/v1/auth/login` takes `email`, `password`, and `device_name`, and
   returns the bearer token in `data.token`. Store it in platform-secure
   storage; never place it in logs, URLs, ordinary preferences, or analytics.
   Tokens expire after 30 days; there is no refresh endpoint. On protected
   `401` responses, clear the session and require sign-in again.
6. Call `GET /api/v1/tenants` with the bearer token and select a returned tenant.
   Send its UUID as `X-Tenant-ID` on tenant-scoped endpoints, including
   `/tenants/current`, attendance, leave, overtime, payroll, reports, and
   notifications. Do not send `tenant_id` in a request body to select a tenant.
   Selection is request-scoped and does not grant authorization. The tenant
   resources expose the active membership role; enforce UI availability using the
   applicable endpoint contract, and handle server authorization failures.
7. `POST /api/v1/auth/logout` revokes the current token and returns `204` with
   no body. Remove its local copy. Do not assume other device tokens are revoked.

### Common mobile endpoints

Paths below are relative to `/api/v1`. Protected tenant-scoped calls require
both `Authorization: Bearer <token>` and `X-Tenant-ID`.

| Purpose | Existing routes | Access |
|---|---|---|
| Current account and tenant | `GET /auth/me`, `GET /tenants`, `GET /tenants/current` | Authenticated account; tenant header only for the current-tenant lookup |
| Employee profile and attendance | `GET /attendance/me/profile`, `/attendance/me/account-link`, `/attendance/me/today`, `/attendance/me/records`; `POST /attendance/me/clock-in`, `/attendance/me/clock-out` | Linked employee |
| Employee leave | `GET /leave/me/types`, `/leave/me/balances`, `/leave/me/requests`; `POST /leave/me/requests`, `/leave/me/requests/{leaveRequest}/cancel` | Linked employee |
| Employee overtime | `GET` and `POST /overtime/me/requests`; `POST /overtime/me/requests/{overtime}/cancel` | Linked employee |
| Published payslips | `GET /payroll/me/payslips`, `/payroll/me/payslips/{payslip}`, `/payroll/me/payslips/{payslip}/pdf` | Linked employee, own published slips |
| Notifications | `GET /notifications`; `PATCH /notifications/{notification}/read` | Eligible recipient in the selected tenant |
| Report summaries | `GET /reports/employees/active`, `/reports/attendance/daily`, `/reports/attendance/monthly`, `/reports/leave`, `/reports/payslips` | Active tenant owner or HR |
| Leave requests | `GET /leave/requests`, `GET /leave/requests/{leaveRequest}` | Active tenant owner or HR; responses include current employee identity and are private, no-store |
| Employee contracts and documents | `GET /employees/{employee}/contracts`, `GET /employees/{employee}/documents` | Active tenant owner or HR; private, no-store. Individual records and document downloads remain owner-only |
| Tenant payslips | `GET /payroll/payslips` | Active tenant owner or HR; includes draft and published amounts |
| Approval | `POST /leave/requests/{leaveRequest}/decision` | Active tenant owner |
| Delivery issues | `GET /notifications/delivery-issues` | Active tenant owner |

Employee self-service requires an active employee membership and current
employee link; owners cannot use employee-self routes as owners. The server
derives employee identity. The API makes the final authorization decision,
even when the client has previously displayed a feature.

For example, after selecting a tenant, a linked employee can submit a full-day
leave request. Obtain `leave_type_id` from `GET /leave/me/types`; the server
determines the employee and approval workflow.

```http
POST /api/v1/leave/me/requests
Accept: application/json
Content-Type: application/json
Authorization: Bearer {{access_token}}
X-Tenant-ID: {{tenant_id}}

{
  "leave_type_id": "{{leave_type_id}}",
  "start_date": "2026-12-10",
  "end_date": "2026-12-11",
  "reason": "Personal leave"
}
```

An accepted request returns `201` with a resource under `data`; it is not an
approval. Balance-tracked requests reserve calendar days and cannot cross
calendar years. See [OpenAPI](openapi.yaml) for validation and error responses.

### Attendance submission

Call `GET /attendance/me/today` for server-resolved state before a clock action.
Clock-in and clock-out are online `multipart/form-data` requests with a required
`Idempotency-Key` and `selfie` file. Include `latitude`, `longitude`,
`accuracy_meters`, and RFC 3339 `captured_at`; `device_id` and
`is_mock_location` are optional. JPEG, PNG, and WebP images are accepted up to
5 MiB, subject to server policy and deployment limits. The client must not
submit employee identity, official punch time, work duration, or geofence
decision. See the [clock request and errors](v1-attendance.md#clock-command-request)
and [OpenAPI](openapi.yaml) for exact fields.

Use a new opaque idempotency key for each new action. If the result is unknown
after a network interruption, retry the same action with the **same key and
unchanged fields and image**; a different command or fingerprint with that key
returns `409`. Do not assume other write endpoints have idempotent retry support.
The server validates location, capture freshness, schedule, and attendance
state; offline clock submission is not implemented.

### Responses, privacy, and recovery

- Most single resources are wrapped in `data`; paginated resources use `data`,
  `links`, and `meta`. Check each OpenAPI operation rather than assuming every
  response has the same shape. Follow pagination only for the configured
  trusted origin; never forward bearer tokens to an untrusted URL.
- Photos and payslip PDFs are private binary responses. Fetch them through the
  authorized endpoint with the required headers; do not assume a public URL
  or put credentials in a query string. Avoid caching or logging sensitive
  content, coordinates, or salary information.
- Handle `400` for a missing/malformed tenant header, `401` for authentication,
  `403` for denied access, `404` for unavailable tenant/resource, `409` for
  conflicts, `422` for validation or domain failures, and `429` with
  `Retry-After` when supplied. Domain errors may include `code`; validation
  errors use `errors`. Do not branch on human-readable message text. After
  an ambiguous write failure, reconcile server state before retrying unless
  that endpoint explicitly documents idempotency.
- Notifications are an API inbox and generic email, not push notifications.
  Delivery is asynchronous and may be skipped or fail; historical events are
  not backfilled. Summary reports count existing records and must not be presented
  as inferred absences. See [reports and notifications](#reports-and-operational-notifications)
  for limitations and production-validation status.

## Flows

### Registration

```mermaid
flowchart LR
    A[Registration request] --> B[Create unverified user]
    B --> C[Create first tenant]
    C --> D[Create owner membership]
    D --> E[Write pending email outbox event]
    E --> F[Commit all records atomically]
    F --> G[Dispatcher enqueues outbox UUID]
    G --> H[Worker sends verification email]
```

### Login

```mermaid
flowchart LR
    A[Login request] --> B[Validate credentials]
    B --> C{Email verified?}
    C -- No --> D[401 Invalid credentials]
    C -- Yes --> E[Issue Sanctum personal access token]
    E --> F[Authenticated API access]
```

### Email verification

```mermaid
sequenceDiagram
    actor User
    participant API as Resend API
    participant Outbox as Email outbox
    participant Dispatcher
    participant Queue as Database queue
    participant Worker
    participant Browser
    User->>API: POST verification-notification
    API->>Outbox: Record intent if account exists and is unverified
    Dispatcher->>Queue: Enqueue job containing outbox UUID
    Queue->>Worker: Execute delivery
    Worker->>User: Send email with fresh 60-minute signed URL
    User->>Browser: Open signed URL (GET)
    Browser-->>User: Confirmation form; account remains unverified
    User->>Browser: Submit form (POST with CSRF token)
    Browser-->>User: Email verified; sign in to get an API token
```

### Tenant access

```mermaid
flowchart LR
    A[Authenticated user] --> B{Email verified?}
    B -- No --> C[403 forbidden]
    B -- Yes --> D[GET tenant API]
    D --> E{X-Tenant-ID required?}
    E -- No --> F[List only the user's memberships]
    E -- Yes --> G[Validate UUID and membership]
    G --> H[Resolve request-scoped tenant context]
```

The context is resolved only on routes with tenant middleware. Tenant IDs supplied by a client select a context; they do not grant access.

## Swagger UI

No Swagger UI route or runtime dependency is installed. Open `openapi.yaml` in a separately run Swagger Editor or Swagger UI. When using a hosted editor, do not paste live credentials, access tokens, signed verification URLs, or production request data. The YAML file is the repository source of truth.

## Contract and security notes

- Registration and resend use generic `202` responses to avoid disclosing account state.
- Login requires email verification; registration and verification do not issue API tokens.
- Sanctum bearer tokens expire after 30 days and logout revokes only the presented personal access token.
- Tenant endpoints require authentication and a verified email. The current-tenant endpoint additionally requires `X-Tenant-ID` and checks membership.
- HR Core endpoints require a verified owner membership in the selected tenant, except employee listing, creation without assignment fields, detail, photo download, assignment and contract history, document metadata lists, company profile reads, department and position lists, work-location list/create, plus individual department, position and work-location reads, which also permit active HR membership. Attendance schedule and location permissions are described in [the attendance reference](v1-attendance.md). Other HR Core and invitation operations remain owner-only.
- HR Core responses use explicit API Resources. They omit tenant IDs and private filesystem paths; private download endpoints enforce the same tenant-owner authorization.
- Verification links are signed and expire after 60 minutes. GET displays a form; only a CSRF-protected POST verifies the address.
- Detailed provider, queue, and deployment constraints remain in [the Phase 1 outbox operations documentation](../development/email-outbox-operations.md) and [release readiness checklist](../development/phase-1-release-readiness.md).

## Monthly salary history

Active, verified tenant owners can record and list monthly base salary in IDR.
Amounts are positive decimal strings with at most 16 integer and two fractional
digits. Dates are calendar dates. Retroactive entries are allowed; recording the
same effective date again creates a new revision without changing previous
records. The salary applicable on a date is the latest effective date on or
before that date, using the highest revision for that date. Minimal payslips
consume this history. A repeated POST creates another revision;
there is no idempotency-key replay contract.

The `employee_salaries` table stores `DECIMAL(18,2)` amounts with tenant-aware
employee and creator-membership foreign keys and a unique employee/date/revision
key. Each insert atomically creates an employee change event identifying the
actor and revision without copying the amount into the event. Rollback refuses
to drop nonempty salary history. Responses are marked private and no-store.

```mermaid
erDiagram
    TENANTS ||--o{ EMPLOYEE_SALARIES : owns
    EMPLOYEES ||--o{ EMPLOYEE_SALARIES : has_history
    TENANT_MEMBERSHIPS ||--o{ EMPLOYEE_SALARIES : records
    EMPLOYEES ||--o{ EMPLOYEE_CHANGE_EVENTS : has_audit
```

Tax, BPJS, overtime integration and payments are not implemented. Salary history
and minimal payslips do not constitute a statutory payroll or compliance calculation.

On 2026-11-14, the salary integration suite passed 5 tests / 147 assertions on
a fresh disposable MySQL 8.4.3 instance. It checked the smallest and largest
accepted decimal amounts through the API and database, simultaneous same-date
revisions from separate connections blocked on the employee lock, audit
atomicity on insert failure, the tenant-aware employee foreign key, and migration rollback
and reapplication on an empty schema. Concurrency tests exercise observed
interleavings, not all possible schedules.

To repeat the opt-in salary suite, use the guarded
`tests/Integration/RunLeaveReassignmentMySql.ps1` runner with `-Suite Salary`,
the official MySQL 8.4.3 Windows ZIP, a short private temporary parent path,
and a PHP executable with `pdo_mysql`. The runner checks the archive hash and
disposable-instance guard and removes its server and data afterward. Its
default suite remains the leave integration suite. SQLite does not prove MySQL
decimal precision or row-lock behavior.

## Owner-confirmed payroll workdays

The payroll workday version API records a separate seven-day weekly pattern for
an existing tenant schedule. An owner confirms the first known effective date
and weekday values; dates before that baseline remain unknown. Later versions,
including retroactive corrections, are appended and audited. Repeating an
effective date creates another revision, with the highest revision applicable.
The latest effective date on or before a given day determines its pattern.

Versions are not inferred from, and do not modify, attendance configuration.
Owners must explicitly maintain them; changing the attendance schedule does
not automatically update payroll history. `payroll_workday_versions` has
tenant-aware schedule and creator foreign keys, a unique date/revision key,
and guarded rollback. Version creation and its configuration event commit
atomically.

## Minimal monthly payslips

Active owners create a draft at `POST /payroll/payslips`, review it, and publish
it with `POST /payroll/payslips/{payslip}/publish`. `PUT /payroll/payslips/{payslip}`
replaces manual components and recalculates the draft. Update and publication
require `expected_version`; a stale version, duplicate employee/month, or
changed source blocks publication. Recalculate and review before retrying.
Published slips are immutable and no correction workflow is implemented.
Owners and HR list tenant slips; only owners read individual tenant slips and PDFs.
Employees with an active current account link
only list and read their own published slips under `/payroll/me/payslips`.
Published slips can be downloaded from the respective `/{payslip}/pdf` paths.
JSON and PDF are private and no-store; PDF downloads are audited.

Amounts are IDR decimal strings; manual allowances and deductions apply in full.
Salary is weighted by scheduled workdays in the employment interval divided by
the month's total scheduled workdays, rounded half-up once to whole rupiah.
Outside employment, the nearest employment-boundary workday pattern determines
the denominator. Salary must exist on the first employment day; each employment
day needs exactly one schedule assignment and confirmed workday version. Zero
workdays, negative net pay, missing history, future months and invalid company
timezones are rejected. The owner-supplied end date is a payroll snapshot, not an
official HR termination date. Drafts are recalculated when salary, schedule or
relevant employee source data changes; published snapshots remain unchanged.

This is not full payroll: taxes, BPJS, automatic overtime or leave adjustments,
payments, statutory compliance, and post-publication corrections are not provided.
SQLite tests do not establish MySQL decimal precision or concurrent lock behavior;
these require separate disposable MySQL validation. Until that validation is
completed, this payslip slice is not ready for production use.

## Reports and operational notifications

The owner and HR summary reports are:

- `GET /reports/employees/active`: `data.active` counts active non-archived
  employees in the selected tenant, without exposing employee details.
- `GET /reports/attendance/daily?date=YYYY-MM-DD` and
  `GET /reports/attendance/monthly?month=YYYY-MM`: counts of recorded clock-ins,
  current clocked-in and completed status, late arrivals, and summed recorded
  worked minutes. Dates refer to each record's location-local work date.
- `GET /reports/leave?from=YYYY-MM-DD&to=YYYY-MM-DD`: current request counts
  by status for requests whose start date falls within the inclusive range
  (maximum 366 calendar days).
- `GET /reports/payslips?month=YYYY-MM`: count of published payslips for the
  payroll month, without amounts.

All reports are tenant-scoped and private/no-store. Attendance summaries do not
infer absence, holidays, or leave; records without clock-in are excluded. They
are live summaries, not historical snapshots.
HR access is limited to these summary routes; the existing detail, approval,
configuration, and management routes remain owner-only.

Operational notifications are created for the current leave approver, the
employee when a leave request is approved or rejected, and the employee when a
payslip is published. Only the current approver is notified; reassignment of the
current step creates another notification. Existing historical events are not
backfilled. `GET /notifications` lists the authenticated recipient's selected
tenant inbox; `PATCH /notifications/{notification}/read` marks an item read.
An active employee link and valid company timezone are required for employee
access. Email is generic and contains no leave details, salary, or private files.

The notification row and email database-queue job are inserted within the
originating business transaction, using the existing `email-outbox` database
queue. Queue configuration must refer to the same database connection; if queue
insertion fails the business transaction is rolled back. A worker for that queue
must run for email delivery. Workers recheck account, membership, employee link,
and current approval step; ineligible recipients are skipped. Delivery is
at-least-once: a crash after provider acceptance may result in a duplicate email.
Provider errors are sanitized, retried up to eight times by the queue, then marked
failed. `GET /notifications/delivery-issues` lets owners inspect skipped/failed
entries, including an employee without an active linked account. Publication or
decision is not blocked for an unavailable employee recipient. Skipped/failed
entries are not automatically replayed when an account is linked or restored;
no retry API is implemented. No real email-provider delivery, MySQL concurrency,
or production deployment has been validated for this slice.

## Scope and reconciliation

The OpenAPI specification covers the implemented API contracts including
initial overtime, minimal payslips, reporting, and operational notifications.
Overtime records planned intervals only: it does
not verify attendance, create attendance occurrences, calculate wages, or
integrate with payroll. Employees submit their own requests and owners can
assign employees; both require the separate sequential owner approval workflow.
Only the creator may cancel a pending request through the appropriate endpoint.
Intervals include an explicit offset on input and are returned in UTC. Pending
and approved intervals cannot overlap for the same employee; touching endpoints
are allowed. An unavailable approver does not trigger automatic approval and
there is currently no overtime approver reassignment. Tenant and creator
identity are resolved server-side. Workflow configuration is snapshotted at
submission, and configuration, submission, decisions, and cancellation are
recorded as tenant-scoped audit events in the same transaction. The additive
overtime migration creates workflow, request, approval-step, and event tables;
its rollback refuses to remove tables containing data.

The remaining Phase 4 leave work has been deferred and Phase 4 is not complete.
It documents Laravel's implicit `HEAD` support for GET routes; HEAD responses
have no body. The landing page and unrelated framework routes are intentionally
excluded. The `/up` response is JSON only when the request asks for JSON;
otherwise Laravel renders HTML. There are no token-refresh or tenant-switch APIs.
