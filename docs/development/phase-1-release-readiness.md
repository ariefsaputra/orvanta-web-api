# Phase 1 Foundation — Release Readiness

Status: implementation and local automated validation passed; external deployment gates remain open. This checklist covers only the Phase 1 foundation and does not authorize a persistent migration or Phase 2 work.

## Audit evidence

- Runtime: Laravel 13.40.0. PHP 8.5.11 is the application runtime; PHP 8.4.24 was used for SQLite tests because the PHP 8.5.11 installation has no `pdo_sqlite`.
- Default SQLite `:memory:` suite: **57 tests, 309 assertions passed**. PHPUnit configuration and the effective SQLite in-memory PDO connection were verified before the run.
- Phase 1.4D disposable integration evidence: **6 MySQL 8.4.3 tests, 181 assertions passed**, including parallel dispatch/idempotency and Mailpit delivery. This is prior local evidence, not a MySQL run during this Phase 1.5 audit.
- Mailpit v1.22.3 received a synthetic verification email in the prior integration run. No real recipient or commercial provider was used.
- PHP syntax: 70 application, bootstrap, configuration, migration, route, and test files checked with no errors.
- Pint, Composer validation, route listing, and scheduler listing passed.
- Security review found no unresolved critical or high severity vulnerability. The identified low-severity login timing difference was fixed and regression-tested.
- The default PHPUnit suites do not include `tests/Integration/`; run the MySQL integration test explicitly only after provisioning and verifying a disposable database with its required guard.

## Completed foundation checks

- [x] Shared-schema tenant foundation and membership-scoped tenant selection are in place; no HRIS operational data modules exist yet.
- [x] Sanctum tokens are issued only after email verification; tenant API routes require authentication, verification, and membership.
- [x] Unknown-user login performs a dummy password hash check to reduce timing-based account enumeration.
- [x] Registration atomically persists the user, first tenant, owner membership, and verification delivery intent.
- [x] Outbox queue payload contains only the event UUID; dispatch uses the same Database Queue connection/transaction and `after_commit=false`.
- [x] Worker lease/fencing, bounded retries, recovery, failure classification, and opt-in retention are covered by implementation and tests.
- [x] Public API route set and scheduler entries were inspected. No employee, attendance, payroll, admin-dashboard, employee-portal, or mobile endpoint was added.
- [x] No persistent database migration or cleanup was run during this audit.

## Required before staging/production release

- [ ] Inventory external clients and partners; approve the `202` registration and verification/login migration plan.
- [ ] Run a read-only verified/unverified user inventory on the intended target and approve user communications and support procedures.
- [ ] Review the target migration state and schema read-only; approve a backup, restore test, deployment window, and migration/rollback procedure.
- [ ] Do not run `composer setup` against a shared or production database; the convenience script invokes `php artisan migrate --force`. Apply reviewed migrations only through the approved deployment procedure.
- [ ] Re-run migration, queue atomicity, concurrency, and recovery validation against the actual target MySQL version and connection/isolation configuration.
- [ ] Configure production `APP_ENV`, `APP_DEBUG=false`, trusted HTTPS `APP_URL`, stable `APP_KEY`, and coordinated versioned outbox HMAC secrets using the deployment secret manager.
- [ ] Select and configure the mail provider; validate TLS/authentication, timeouts, exception classification, and delivery using an approved non-production sink/recipient.
- [ ] Deploy and verify the scheduler and dedicated supervised outbox workers. Exercise graceful restart and forced termination/recovery in the target runtime.
- [ ] Confirm shared cache/session behavior across instances so login, registration, resend, and verification-link throttles remain effective.
- [ ] Confirm timeout ordering: SMTP I/O timeout is below the 45-second worker timeout; queue `retry_after` is 60 seconds; outbox lease is 90 seconds. Verify actual provider latency, process manager, and clock synchronization.
- [ ] Configure ownership and alert response for pending age/backlog, stale queue jobs, expired leases, dispatch errors, terminal failures, and retry exhaustion.
- [ ] Obtain explicit privacy/operations approval for the proposed 90-day terminal retention and idempotency window. Cleanup remains disabled and unscheduled.
- [ ] Rehearse the application rollback with queue work paused and pending delivery intent preserved. Do not automatically reverse production migrations.
- [ ] Confirm deploy-time configuration matches the target's database, queue, mail, URL, cache, secrets, and worker settings; `.env.example` is only a local template.
- [ ] Validate that a browser POST without a valid CSRF token is rejected by the deployed web middleware; the automated verification flow tests do not explicitly assert CSRF rejection.

## Known validation limits

- No disposable MySQL server was listening on the integration port during this audit, and Mailpit was not running. The Phase 1.4D MySQL/Mailpit evidence above was not repeated.
- Commercial-provider compatibility, deliverability, a worker killed during an in-flight SMTP exchange, a deployed Supervisor/process manager, production monitoring, and target rollback infrastructure have not been validated.
- The checkout has no Git metadata, so this audit could not establish a Git diff or tracked/untracked status.
- No standalone PRD or `docs/database/` design document is present. Product/API decisions and schema/ERD details are currently maintained in the Phase 1 architecture documents.

## Final safety state

- Development, staging, and production databases were not modified.
- No email was sent during this audit.
- No Phase 2 work was started.
- Production readiness is **not established** until all required external gates above are closed.
