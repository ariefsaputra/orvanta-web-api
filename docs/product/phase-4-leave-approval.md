# Phase 4 - Leave Request and Approval

Status: leave request, manual approver reassignment, and initial manual leave
balance slices. Phase 4
as a whole is not complete. Remaining Phase 4 development has been deferred
while the initial Phase 5 overtime slice is developed.

## Business rules

Owners configure tenant leave types and an ordered workflow of verified,
active tenant owners. An employee submits a full-day date range and a reason;
pending and approved requests cannot overlap. Employees may cancel their own
pending requests. A rejection requires a reason. Accrual, carryover, holiday
calculation, and attendance integration are not implemented.

## Manual leave balances

Balance tracking is optional per leave type and is disabled by default.
An active owner sets the total allocation for an employee, leave type and
calendar year. Allocations cannot be reduced below the sum of reserved and
used days; changes are recorded with the actor and old/new totals.

For a tracked type, a request reserves every calendar day in its inclusive
date range, including weekends and holidays. Missing or insufficient allocations
are rejected, as are ranges crossing calendar years. Final approval converts
the reservation to used days; rejection or pending cancellation releases it.
Earlier approval steps do not consume it. Existing requests without a
reservation remain untracked when balance tracking is enabled later. Disabling
tracking does not change reservations already made.

There is no automatic entitlement, accrual, carryover, holiday exclusion, or
adjustment of attendance. Employees may read only their own balances; owners
manage allocations within their tenant.

## Approval workflow and reassignment

Submission snapshots the original workflow. Each step is approved in sequence;
rejection ends the request. An active owner may manually reassign any pending
step on a pending request to a different active, verified owner in the same
tenant. The original snapshot and completed steps remain unchanged.

Reassignment requires the expected current approver. A stale expectation
returns a conflict. The transaction locks the principals, request and step,
and records the actor, step number, previous and replacement approvers in a
`approver_reassigned` event. A disabled owner or revoked membership cannot
approve. No approval or reassignment occurs automatically; if there is no
eligible replacement the request remains pending.

## API and database

See [OpenAPI](../api/openapi.yaml) for the owner reassignment endpoint and the
existing request and approval routes. Owner responses expose each step's
current approver ID; employee responses do not. Reassignment reuses the
existing tenant-aware step and event tables and adds no schema migration.
The manual balance slice adds tenant-scoped balance, reservation and allocation
event tables and a balance-tracking flag on leave types. See the same OpenAPI
document for owner allocation/listing and employee balance-listing endpoints.

## Testing and audit

Feature tests cover reassignment authorization, tenant isolation, eligible
owners, completed steps, preserved snapshot and approval history, audit data,
stale requests, and subsequent approval. SQLite tests do not establish MySQL
row-lock behavior.

On 2026-11-14, the Leave feature suite passed 5 tests / 91 assertions and the
default SQLite full suite passed 131 tests / 983 assertions. On a freshly
initialized disposable MySQL 8.4.3 server, the guarded Leave integration
suite passed 6 tests / 596 assertions. Its tests cover:

- Leave migration rollback and reapplication on an empty disposable schema.
- Parallel reassignment, reassignment versus approval, and reassignment versus
  employee cancellation. The workers use separate connections and are observed
  waiting on the request lock before it is released.
- Multiple reassignments, a stale retry with no duplicate audit event, and
  cross-tenant access denial. The stale retry returns a conflict; this endpoint
  does not implement an idempotency-key replay contract.
- Rollback of the reassignment when an injected audit insert fails, preserving
  both the original approver and the absence of an audit event.

After adding manual balances, the Leave balance and approval feature tests
passed 12 tests / 163 assertions, and the SQLite default suite passed 138
tests / 1,055 assertions. On disposable MySQL 8.4.3, the integration suite
passed 7 tests / 472 assertions, including parallel submissions competing for
the last available day and rollback/reapplication of the new migration.
The MySQL run used a fresh schema and did not modify a persistent database.

The race tests exercise whichever valid ordering occurs in each run, not every
possible scheduling interleaving. The default PHPUnit suites do not include
the opt-in MySQL integration directory.

YAML parsing, local references, unique operation IDs and API route coverage
(98/98 non-HEAD operations) passed. Local structural validation with
`openapi-spec-validator` 0.7.2 also passed for OpenAPI 3.1.0; the validator was
installed temporarily outside the application and removed after use.

### Windows disposable MySQL runner

The opt-in runner is `tests/Integration/RunLeaveReassignmentMySql.ps1`. Supply
the official MySQL 8.4.3 Windows ZIP, an existing temporary parent directory,
and a PHP executable:

```powershell
.\tests\Integration\RunLeaveReassignmentMySql.ps1 `
    -Archive '<path-to-mysql-8.4.3-winx64.zip>' `
    -TemporaryRoot '<existing-private-temporary-parent>' `
    -Php '<path-to-php.exe>'
```

The runner verifies the archive SHA-256, requires port 3307 to be free, and
creates a unique ACL-protected directory, datadir, schema, scoped account, and
guard. The test verifies the server, account, schema, isolation level and
guard before migrating. It does not use or alter the development database.
The runner captures stdout and stderr separately, checks process timeouts and
the PHPUnit report, and removes its server and temporary directory. On
failure it retains a sanitized diagnostic log in the supplied temporary parent
with access restricted to the current Windows identity. Both successful cleanup
and cleanup after an intentionally invalid test runner were exercised.

Earlier provisioning attempts failed because an `icacls` argument containing
the Windows account name with spaces was malformed, and because native process
output and exit-code handling were unreliable. The runner uses the identity SID
for localized ACLs and retains process handles while checking exit codes. No
existing project ACL, persistent database, or pre-existing service was changed.
