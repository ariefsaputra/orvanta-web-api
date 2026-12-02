# Email Outbox Operations Runbook

Status: operational guidance for the Phase 1.4C transactional outbox. Provider credentials, production deployment, retention approval, and production readiness remain separate decisions.

## Operational notifications

Phase 7 operational notification emails use the same `email-outbox` database
queue but do not use the verification outbox table or its dispatcher. Their
notification row and queue job are inserted in the business transaction using
the same database connection. Run the existing `email-outbox` worker for
delivery. If queue insertion fails, the originating transaction rolls back.
The generic email does not contain leave details or payslip amounts.

The worker rechecks recipient eligibility and the current leave approval step.
It retries failures up to eight times; the owner-only
`GET /api/v1/notifications/delivery-issues` lists failed and skipped records.
Linking an employee later does not automatically replay a skipped notification;
there is currently no retry API. Queue delivery is at-least-once, and a crash
after the mail provider accepts a message can lead to a duplicate. Provider
delivery and the new notification queue's MySQL concurrency behavior have not
been externally validated.

## Safety boundaries

- The local development database configured by `.env` is not an integration-test database. Never point the MySQL integration suite at it.
- The MySQL integration suite requires `APP_ENV=testing`, MySQL 8.4, loopback host `127.0.0.1`, port `3307`, a database named with the `orvanta_phase14d_it_` prefix, and a matching one-time guard row. It verifies those values and the authenticated MySQL account before invoking `migrate:fresh`.
- `migrate:fresh` is destructive. It is allowed only on a newly initialized disposable MySQL datadir and dedicated schema with a database-scoped test account. The schema must not contain data to retain.
- The test server must bind only to `127.0.0.1`; do not expose its empty-root initialization or test credentials to a network.
- Mail integration targets a non-delivering Mailpit sink on loopback SMTP port `1025` and its HTTP API on port `8025`. Use only `.test` recipients. Never use a real recipient or production provider.
- Do not enable retention cleanup or run `email-outbox:prune` during deployment or routine development. The proposed 90-day policy still needs approval.

## Disposable MySQL integration tests (Windows PowerShell)

Use the installed MySQL 8.4 binaries to start a second server with an empty, unique datadir. Do not reuse the Laragon data directory or port `3306`.

```powershell
$mysqlRoot = 'C:\laragon-2026\bin\mysql\mysql-8.4.3-winx64'
$mysqld = Join-Path $mysqlRoot 'bin\mysqld.exe'
$mysql = Join-Path $mysqlRoot 'bin\mysql.exe'
$testData = Join-Path $env:TEMP ('orvanta-phase-1-4d-' + [guid]::NewGuid().ToString('N'))
$testDatabase = 'orvanta_phase14d_it_' + [guid]::NewGuid().ToString('N')
$testUser = 'orvanta_phase14d_test'
$testGuard = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$testPassword = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')

New-Item -ItemType Directory -Path $testData
& $mysqld --no-defaults --initialize-insecure --basedir=$mysqlRoot --datadir=$testData --console
```

Start `mysqld` using `--no-defaults`, that new `--datadir`, `--bind-address=127.0.0.1`, and `--port=3307`. Record its exact PID and command line. Before creating a schema, query `VERSION()`, `DATABASE()`, `@@hostname`, `@@port`, and `CURRENT_USER()` through `127.0.0.1:3307`; stop if they do not identify the new instance.

Use the temporary server's local administrative account to create the schema, a database-scoped test account, and a guard table. The guard value is a random 64-character hexadecimal string and must be passed to PHPUnit. Keep the password in the process environment rather than a command-line argument.

```sql
CREATE DATABASE <unique_test_database> CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER '<test_user>'@'127.0.0.1' IDENTIFIED BY '<temporary_password>';
GRANT ALL PRIVILEGES ON <unique_test_database>.* TO '<test_user>'@'127.0.0.1';
CREATE TABLE <unique_test_database>.orvanta_mysql_test_guard (
    guard_value CHAR(64) PRIMARY KEY
) ENGINE=InnoDB;
INSERT INTO <unique_test_database>.orvanta_mysql_test_guard (guard_value)
VALUES ('<random_64_character_guard>');
```

Set the following environment values in the same PowerShell session that runs the suite:

```powershell
$env:ORVANTA_MYSQL_INTEGRATION = '1'
$env:ORVANTA_MYSQL_TEST_GUARD = '<random_64_character_guard>'
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3307'
$env:DB_DATABASE = '<unique_test_database>'
$env:DB_USERNAME = '<test_user>'
$env:DB_PASSWORD = '<temporary_password>'
$env:DB_URL = ''
$env:DB_QUEUE_CONNECTION = 'mysql'

& 'C:\laragon-2026\bin\php\php-8.5.11-Win32-vs17-x64\php.exe' `
  'vendor\bin\phpunit' --no-coverage 'tests\Integration\EmailOutboxMySqlIntegrationTest.php'
```

The suite checks the connection and guard before each migration, then runs `migrate:fresh` on that disposable schema. It validates MySQL schema types, indexes, InnoDB and FK behavior, migration rollback/re-apply, transactional queue rollback, two concurrent dispatcher processes, idempotency conflict recovery under `REPEATABLE READ`, delivery retry/permanent-failure transitions, recovery/fencing, and a real one-shot queue worker.

The normal PHPUnit configuration remains SQLite `:memory:`. The separate MySQL integration file is invoked explicitly and is not included in the default `Unit`/`Feature` suites.

## Mailpit delivery check

The MySQL integration suite's end-to-end test submits registration, dispatches the outbox row, starts a real `queue:work --once` child process, and verifies the message through Mailpit's API. It checks the signed URL and 60-minute expiry, confirms GET does not verify, confirms POST does, exercises the verified tenant API gate, and runs a duplicate job without a second message.

Only the local sink is tested. This is not a test of SMTP authentication, TLS, a production provider, deliverability, spam handling, or inbox receipt. The implementation classifies common SMTP/HTTP responses, but actual provider exception/status mappings must be confirmed against the selected provider before enabling it.

## Production process configuration example

Run the scheduler under the deployment's process manager (or Laravel's supported scheduler integration). For cron:

```cron
* * * * * cd /var/www/orvanta && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Example Supervisor worker group; replace paths and OS user for the deployment. Keep the timeout ordering `worker timeout 45s < database queue retry_after 60s < outbox lease 90s`.

```ini
[program:orvanta-email-outbox-worker]
directory=/var/www/orvanta
command=/usr/bin/php artisan queue:work email-outbox --queue=email-outbox --sleep=1 --tries=0 --timeout=45 --memory=256 --max-time=3600
process_name=%(program_name)s_%(process_num)02d
numprocs=2
user=www-data
autostart=true
autorestart=true
startsecs=2
stopasgroup=true
killasgroup=true
stopwaitsecs=55
redirect_stderr=true
stdout_logfile=/var/log/orvanta/email-outbox-worker-%(process_num)02d.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=5
```

The example is not deployed or validated against a production Supervisor installation. Ensure the worker and scheduler use the same release, environment, database, cache, `APP_KEY`, and secret versions as the web process. Do not expose process-environment secrets in supervisor status output or logs.

## Routine operations

Inspect status and sanitized failure codes:

```sh
php artisan email-outbox:status --limit=20
```

The command reports counts, due-pending age, aged queue records, expired leases, queue depth, and a bounded list of outbox UUIDs and sanitized failure codes. It does not show recipients, payloads, signed links, or raw provider errors.

Dispatch and recover are scheduled every minute. Operators may also run bounded commands manually:

```sh
php artisan email-outbox:dispatch --limit=100
php artisan email-outbox:recover --limit=100
```

Do not manually change lifecycle state with SQL. For a terminal failed verification, first resolve the provider/configuration fault. Prefer the public rate-limited resend flow, which records a new delivery intent. Escalate manual replay of an existing event through an approved, audited procedure; no operator replay command is currently provided.

Alert on sustained growth in due pending work, oldest pending age, stale queued records, expired leases, dispatch errors at the configured cumulative threshold (default five), terminal delivery failures, and retry exhaustion. The application emits sanitized structured log events; external log aggregation, alert rules, ownership, and response SLAs must be configured by operations.

## Restart and recovery

Gracefully restart only the outbox workers after a release or configuration change:

```sh
sudo supervisorctl restart orvanta-email-outbox-worker:*
```

Avoid a global `queue:restart` when unrelated workers share the application cache. Supervisor restarts the dedicated workers; a job interrupted after its claim remains protected by its lease and queue retry. After `retry_after`, queue redelivery or `email-outbox:recover` reconciles expired work. The outbox remains the durable source of delivery intent.

For incidents:

1. Stop or pause only the outbox worker group if it is producing unsafe mail; do not delete queue rows.
2. Inspect status counts and sanitized error codes. Check provider health/configuration without printing credentials or message URLs.
3. Correct the underlying issue and verify delivery against the approved sink/test recipient.
4. Restart the dedicated worker group and allow the scheduled recovery/dispatcher to proceed.
5. Confirm queue depth falls, events leave active states correctly, and logs contain no recipient or signed URL.
6. If an event is terminally failed, use the authorized resend/replay procedure; do not mark a user verified manually.

Provider acceptance is not inbox delivery. A crash after provider acceptance but before the `processed` update can produce an at-least-once duplicate email.

## Deployment and rollback

1. Confirm production secrets and the coordinated HMAC active version on every instance; do not deploy mixed active versions.
2. Confirm MySQL version/schema, same-connection Database Queue wiring, `after_commit=false`, and timeout ordering on the actual environment.
3. Obtain database backup/restore confirmation and reconcile current migration state read-only.
4. Apply reviewed migrations only in an explicitly approved deployment window after staging validation. Do not execute migrations as a side effect of this runbook or enable the worker before schema/configuration checks pass.
5. Deploy application code, start scheduler and outbox workers, and perform a provider-approved sink/safe-recipient smoke test.
6. Monitor queue/outbox age, sanitized failure codes, retry exhaustion, and worker restart behavior.

For rollback, pause the outbox scheduler and worker group first. Prefer application rollback while leaving additive schema and delivery records intact. Do not automatically run `migrate:rollback` in production: it may remove delivery intent and idempotency records. Re-enable workers only after code/schema compatibility and pending work are reviewed.

Cleanup remains disabled and unscheduled. The proposed 90-day retention requires explicit privacy/operations approval; any manual cleanup additionally requires `EMAIL_OUTBOX_CLEANUP_ENABLED=true` and `email-outbox:prune --force` after reviewing the cutoff.

## Current validation boundary

The disposable local integration run used a fresh MySQL 8.4.3 datadir on loopback port 3307, an isolated schema and scoped database account, plus a random guard row checked before migrations. All 6 MySQL integration tests passed with 181 assertions. At that Phase 1.4D run, the default SQLite `:memory:` suite passed with 56 tests and 306 assertions on PHP 8.4.24, where `pdo_sqlite` is available. The Phase 1.5 foundation audit expanded the suite to 57 tests and 309 assertions. PHP 8.5.11 lacks `pdo_sqlite` in this environment; it was used for the MySQL integration run. Syntax, Pint, Composer manifest validation, API route listing, and scheduler listing also passed.

Mailpit v1.22.3 was used as the non-delivering SMTP sink. Its end-to-end test ran a real one-shot Laravel queue worker, verified a signed 60-minute URL, confirmed GET did not verify while POST did, and checked a duplicate job did not send a second message. Only synthetic `.test` recipients were used. No development, staging, or production database was migrated or modified; no real recipient or production provider was used; and Phase 2 was not started.

The run did not validate a killed worker during an in-flight SMTP exchange, a real Supervisor deployment, a selected commercial SMTP provider or its TLS/authentication and exception mappings, provider deliverability, production monitoring/alerting, or production rollback infrastructure. Those remain explicit operational gates. Do not treat this local validation as production-readiness evidence.
