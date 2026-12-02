# Phase 2 HR Core Test Plan

The default feature suite uses PHPUnit's isolated SQLite `:memory:` connection and `RefreshDatabase`. MySQL integration must use a newly initialized disposable server/datadir and a database-scoped test account; never run Artisan migrations against the `.env` MySQL connection. Use `Storage::fake('hr-private')` for application file tests.

## Automated coverage

- `HrCoreApiTest` covers company-profile tenant ownership, organization CRUD/deactivation and hierarchy cycles, location validation, owner/member/verified-email authorization, two-tenant read/write/delete isolation and database FK isolation, employee CRUD/status/archive and separation from login users, assignment transfers/history and manager cycles, employee-number validation, contract overlap/update/history, private employee/company file replacement and document downloads/archive, CSV valid/invalid/duplicate/reference/row-count/file-size handling, atomicity, and safe resource fields.
- `AuthenticationApiTest` covers IP/email rate limits and confirms forwarded IP headers are ignored unless their proxy source is allowlisted.
- Run the Phase 1 authentication, verification, tenant isolation, and outbox regression suites unchanged.

## Phase 2.1 local validation evidence (2026-11-10)

- MySQL: MySQL Community Server 8.4.3 and PHP 8.5.11 with `pdo_mysql`; HR Core tests passed **16 tests / 195 assertions**.
- Full MySQL regression: **75 tests / 506 assertions passed** with `CACHE_STORE=database`, covering Phase 1 authentication, email verification, tenant isolation, and HR Core.
- Separate guarded MySQL/outbox integration suite: **6 tests / 181 assertions passed** on a second disposable MySQL 8.4.3 datadir with a schema-scoped account and loopback Mailpit sink.
- SQLite regression: PHP 8.4.24 with `pdo_sqlite`; **75 tests / 506 assertions passed**.
- All ten Phase 1 and Phase 2 migrations applied on the disposable HR test schema; all ten rolled back and reapplied successfully after verifying the schema contained no test business data.
- The HR schema had 22 tables, all InnoDB, using `utf8mb4_unicode_ci`; metadata inspection found ten composite foreign-key constraints and the expected tenant-scoped unique indexes. Tenant isolation and composite-FK rejection also passed through MySQL API/database tests.
- MySQL tests used unique schemas on loopback-only ports and newly initialized datadirs. Database cache and limiter behavior was exercised on one server; no real multi-instance deployment was available.

## Local quality checks

- Focused Phase 2 feature tests, then the complete PHPUnit suite.
- PHP syntax validation and Pint.
- Composer manifest validation without dependency changes.
- Full route list and middleware inspection.
- OpenAPI YAML syntax, local `$ref` resolution, and route/path/method comparison.
- Local documentation links and consistency review.
- Deployment controls and external validation gates are recorded in the [HR Core deployment runbook](phase-2-hr-core-deployment.md).

Final local checks: Pint passed for all changed PHP files, PHP syntax passed for 130 application/configuration/migration/route/test files, and `composer validate --no-check-publish` passed. The OpenAPI 3.1 YAML parsed, all 299 local references resolved, and 54 documented API/verification/health route operations matched runtime routes (implicit `HEAD` excluded). The effective API middleware order and rate limits were also inspected. These checks do not replace the external deployment gates below.

## External validation still required

The local MySQL run does not establish compatibility with the actual deployment server/SQL mode, production query plans or load, real multi-instance cache and private-file sharing, production filesystem ACLs, malware scanning, reverse-proxy/PHP body-size limits, trusted-proxy network rules, backup encryption/retention/recovery, HR data retention, or an approved deployment rollback. Validate those with deployment owners. No production or staging migration/deployment was performed.
