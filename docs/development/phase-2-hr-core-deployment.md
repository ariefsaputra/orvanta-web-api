# Phase 2 HR Core Deployment Runbook

Status: deployment procedure and controls for Phase 2 HR Core. This is not
authorization to deploy or migrate any persistent environment.

## 1. Supported database and migration controls

- Target MySQL 8.4 with InnoDB, `utf8mb4`, and the approved database collation.
  The application connection defaults to `utf8mb4_unicode_ci`; confirm the
  target's effective database and table collations before rollout.
- Apply the committed Phase 1 and Phase 2 migrations in timestamp order using
  `php artisan migrate:status` and a reviewed `php artisan migrate --pretend`.
- Take and verify a restorable backup before applying migrations. Run
  `php artisan migrate --force` only in an approved deployment window after
  confirming the environment, host, port, database, authenticated account,
  migration state, backup, and restore owner.
- Never use `migrate:fresh`, `migrate:reset`, `db:wipe`, or an unreviewed
  `migrate:rollback` against development data, staging, or production.
- The Phase 2 `down()` migrations drop HR Core tables and therefore destroy
  HR data. A code rollback does not authorize a schema rollback. Prefer a
  forward-compatible application rollback; restore the database only under an
  approved recovery plan and only to a separate verified target first.
- Validate the Phase 2 migration rollback/re-apply only on an empty disposable
  database. Reconcile production migration history read-only; do not infer it
  from this repository's test database.

## 2. Backup, restore, and database recovery

- Capture a consistent database backup using the organization's approved
  encrypted backup system. For logical MySQL backups, use a dedicated
  least-privilege account and a consistent snapshot (for example
  `mysqldump --single-transaction` for InnoDB); separately preserve required
  routines, triggers, events, grants, and point-in-time recovery/binlog state
  according to the platform's standard.
- Protect backup files, command output, and credentials. Do not put database
  passwords on a shared command line or in shell history.
- Test restoration into an isolated recovery database and verify application
  reads, migration history, row counts, and tenant-aware foreign keys before
  approving a release.
- Database backups and HR file backups must be coordinated and encrypted. A
  successful database restore alone does not recover document/photo/logo bytes.

## 3. Private HR file storage

- `hr-private` is a non-public local disk rooted at
  `storage/app/private/hr-core`; it is not the `public` disk and must not be
  linked into the web root.
- Grant read/write access only to the application processes that upload or
  serve files (web and required queue workers). Deny direct web-server static
  serving and access by unrelated OS users. Verify effective ACLs/permissions
  on the resolved path after deployment; local fake-disk tests do not establish
  production ACLs.
- In a multi-instance deployment, all authorized application instances need a
  consistent private storage backend. Do not silently use separate node-local
  filesystems if uploads must be available on every node. Choose any shared
  storage service only through a separately approved architecture decision.
- Back up private files with encryption and access auditing. Define retention,
  recovery point/recovery time objectives, restore ordering, and periodic
  recovery tests with the privacy and operations owners.
- Upload scanning/antivirus integration is not implemented. Before production,
  document an approved scanning/quarantine control and incident procedure;
  enforce request/body-size limits at the reverse proxy and PHP runtime as well
  as application-level MIME, extension, and size validation.
- Documents are archived without deleting file bytes. Employee and company
  file erasure/retention policy needs explicit approval; do not enable ad hoc
  cleanup.

## 4. Cache and rate limiting

- The project default is `CACHE_STORE=database`. The database cache table is
  created by the Laravel baseline migration; all application instances must
  use the same cache backend/database and compatible prefix so limiter buckets
  are shared. A Redis cache is an alternative only when provisioned and
  approved. `array` and per-node `file` caches are not suitable for aggregate
  multi-instance rate enforcement.
- HR API limiters are IP-keyed (120 requests/minute); upload/import routes
  additionally allow 10/minute. Authentication routes also use email-keyed
  buckets. HR throttle middleware executes after authentication, email
  verification, tenant resolution, and owner authorization. HR limiter buckets
  are intentionally keyed by source IP rather than user or tenant.
- Forwarded client IPs are not trusted by default. `TRUSTED_PROXIES` accepts a
  comma-separated allowlist of explicit proxy IPs/CIDRs; wildcard and
  `REMOTE_ADDR` entries are rejected. Keep it empty when the application is
  directly exposed. Behind a load balancer, configure only its actual
  addresses, require it to overwrite/normalize forwarding headers, and firewall
  the application so clients cannot bypass the trusted proxy. Do not use `*`
  or trust forwarding headers from arbitrary sources. Rebuild cached config
  after an approved environment change.
- Rate limiting with the database cache was exercised in the local MySQL
  suite. A real multi-instance deployment and proxy/network policy were not
  available for this validation and remain release checks.

## 5. Authorization, tenant isolation, and monitoring

- Every HR Core request requires Sanctum authentication, verified email,
  selected tenant membership, and `owner` membership. Members receive `403`;
  there is no super-admin bypass. This owner-only rule remains until a
  separately approved permission model exists.
- Employee records are not login accounts. Employee status changes do not
  revoke Sanctum tokens or mutate user accounts.
- Monitor migration failures, DB connection/lock errors, 4xx/5xx rates,
  throttling, private-storage errors, upload rejections, and import failures.
  Do not log document contents, private file paths, access tokens, or sensitive
  employee fields. Assign alert ownership before release.
- Set production `APP_ENV`, `APP_DEBUG=false`, HTTPS `APP_URL`, stable
  `APP_KEY`, database credentials, queue/mail configuration, and approved
  secret values through the deployment secret manager. Verify config cache
  after changes.

## 6. Validation evidence and remaining external gates

The Phase 2.1 local verification used two newly initialized MySQL 8.4.3
datadirs, loopback-only ports, unique disposable schemas, and accounts scoped
to those schemas. It applied all ten migrations and inspected InnoDB,
collation, foreign keys, composite tenant keys, uniqueness, indexes, and
nullable columns. HR Core feature tests and the full PHPUnit suite passed
against the disposable MySQL database; the guarded transactional-outbox suite
also passed against a separate disposable schema and local Mailpit sink.
No development, staging, or production database was used.

Before a real deployment, separately validate the target MySQL patch version,
SQL mode, schema/grants, backup and restore, private storage permissions,
cross-instance storage/cache, trusted proxy ranges/network rules, antivirus or
approved scanning control, data retention, monitoring, and rollback procedure.
The local integration results do not replace those checks. No deployment was
performed by this runbook.
