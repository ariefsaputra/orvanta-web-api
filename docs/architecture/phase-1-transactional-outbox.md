# Phase 1 Transactional Outbox — Email Verification

Status: Phase 1.4C implementation reference with Phase 1.4D disposable-MySQL validation recorded below. Scope is limited to Phase 1 verification delivery and does not change the authentication/email verification contract or start Phase 2.

The development database target is MySQL 8.4. Staging and production compatibility must be validated independently against their actual server versions, SQL modes, schema, and queue configuration.

## Goals and invariants

- User, first tenant, owner membership, and initial email-delivery intent either all commit or none commit.
- Registration remains `202 Accepted`, generic, and does not issue a Sanctum token.
- Resend remains generic and creates a new delivery intent only for an existing unverified user.
- Laravel Database Queue is the MVP transport. Outbox state and the `jobs` insert must share the same database connection and transaction.
- MySQL 8.4 is the development target; staging and production compatibility are separate validation gates.
- Delivery is limited to 8 attempts with 30-second exponential backoff, capped at 6 hours with bounded jitter.
- The outbox is a durable delivery-work ledger, not an audit log or a source of authentication.
- No raw verification URL, signed URL, verification token, password, or SMTP credential is stored in the outbox.
- Email delivery is asynchronous and at-least-once. Exactly-once delivery to an inbox cannot be guaranteed by a database transaction.

## 1. Database design

### ERD

```mermaid
erDiagram
    USERS ||--o{ TENANT_MEMBERSHIPS : "FK user_id"
    TENANTS ||--o{ TENANT_MEMBERSHIPS : "FK tenant_id"
    USERS ||--o{ EMAIL_OUTBOX : "FK user_id ON DELETE CASCADE"

    USERS {
        bigint id PK
        string email UK
        timestamp email_verified_at
    }

    TENANTS {
        uuid id PK
        string name
    }

    TENANT_MEMBERSHIPS {
        uuid tenant_id PK, FK
        bigint user_id PK, FK
        string role
    }

    EMAIL_OUTBOX {
        uuid id PK
        bigint user_id FK
        string event_type
        json payload
        string status
        unsigned_smallint attempts
        unsigned_integer dispatch_attempts
        timestamp available_at
        timestamp queued_at
        unsigned_bigint queue_job_id
        timestamp processing_started_at
        timestamp lease_expires_at
        uuid lease_token
        timestamp processed_at
        timestamp failed_at
        timestamp cancelled_at
        string idempotency_key_hash
        unsigned_tinyint idempotency_key_version
        string last_error_stage
        string last_error_code
        string error_summary
        string cancellation_reason
        timestamp created_at
        timestamp updated_at
    }
```

ERD connectors above represent actual foreign keys only: `tenant_memberships` references users and tenants, and `email_outbox.user_id` references users with `ON DELETE CASCADE`. There is deliberately no `JOBS` entity/foreign key in this ERD. Laravel's existing `jobs` table relates logically to the outbox only because its serialized job payload contains the outbox UUID; the generic queue schema has no outbox foreign key.

### Proposed schema

| Column | Type / constraint | Purpose |
|---|---|---|
| `id` | `$table->uuid('id')->primary()` | Stable event identifier generated with Laravel's UUID convention. Use Laravel's consistent UUID column representation; do not mix `CHAR(36)` and `BINARY(16)`. Verify generated DDL and index size on MySQL 8.4 staging and separately on actual staging/production versions. |
| `user_id` | `foreignId`, indexed by FK, references `users.id`, `cascadeOnDelete` | Aggregate reference. The current user primary key is bigint; tenant UUID policy does not change it. Deleting a user removes associated delivery work; outbox rows are not retained as audit evidence. |
| `event_type` | String, length 100 | Allowlisted event name, initially `email_verification_requested`. Do not accept arbitrary types from the request. |
| `payload` | MySQL JSON, non-null, size-bounded by application validation | Versioned, non-secret template metadata only, for example `{"schema_version":1}` and a supported locale. Load recipient email and current verification state from the user row at processing time. Never include email, URL, token, password, SMTP settings, or rendered message body. |
| `status` | String, length 20, covered by composite lifecycle indexes | Lifecycle value: `pending`, `queued`, `processing`, `processed`, `failed`, or `cancelled`. Validate state transitions in application logic. |
| `attempts` | Unsigned small integer, default 0 | Number of actual delivery attempts started, not dispatcher polls. |
| `dispatch_attempts` | Unsigned integer, default 0 | Number of dispatcher attempts, kept separate from delivery `attempts`. The application must guard against overflow and use an explicit configured dispatch-attempt policy. |
| `available_at` | UTC timestamp, indexed with status | Earliest time dispatcher may enqueue or retry work. |
| `queued_at` | Nullable UTC timestamp | Last successful enqueue time; supports queue-delay monitoring and stale-queue recovery. |
| `queue_job_id` | Nullable unsigned bigint | Primary key of the corresponding Laravel database queue row. Stored with the `queued` transition so recovery can detect missing jobs without searching serialized payloads. |
| `processing_started_at` | Nullable UTC timestamp | Start of the current delivery claim. |
| `lease_expires_at` | Nullable UTC timestamp, indexed with status | Expiry of the worker claim; enables recovery from terminated workers. |
| `lease_token` | Nullable UUID | Per-claim fencing value generated with Laravel's UUID convention. A stale worker cannot finalize a claim that has been replaced. |
| `processed_at` | Nullable UTC timestamp | Time mail provider accepted the send operation; does not prove inbox delivery. |
| `failed_at` | Nullable UTC timestamp | Time the event became terminally failed. |
| `cancelled_at` | Nullable UTC timestamp | Time the event was intentionally suppressed, for example because the user was already verified. |
| `idempotency_key_hash` | `CHAR(64)`, non-null | HMAC-SHA-256 of the scoped logical idempotency key; never persist the raw `Idempotency-Key`. |
| `idempotency_key_version` | Unsigned tiny integer, non-null | Identifies the server-side HMAC key version used for deduplication; retain the corresponding secret for at least the key's deduplication/retention window. |
| `last_error_stage` | Nullable string, length 20 | `dispatch` or `delivery`; distinguishes queue insertion errors from SMTP/delivery errors. |
| `last_error_code` | Nullable string, length 100 | Sanitized internal exception/provider category; never a raw exception or provider response. |
| `error_summary` | Nullable `VARCHAR(1000)` | Sanitized short internal explanation; no recipient address, message, signed URL, SMTP credential, or provider response containing PII. Truncate before persistence. |
| `cancellation_reason` | Nullable string, length 50 | Internal allowlisted reason, including `user_verified` or `user_missing`; not returned to clients. |
| `created_at`, `updated_at` | UTC timestamps | Creation and lifecycle update times. |

Use InnoDB and Laravel's UUID schema conventions. Define the following indexes explicitly; avoid redundant standalone indexes where the leftmost prefix of a composite index already serves the query:

- `(status, available_at, id)` for dispatcher polling and bounded ordered batches.
- `(status, queued_at, id)` for bounded stale-queue recovery.
- `(status, lease_expires_at, id)` for stale lease and queue recovery.
- `(user_id, event_type, created_at)` for scoped operations and retention/diagnostic lookup.
- Unique `(idempotency_key_version, idempotency_key_hash)` for request deduplication.
- The FK on `user_id`; it may be covered by the leftmost column of the user/event/created index depending on generated schema, so inspect the actual DDL to avoid unnecessary duplicate indexes.

MySQL 8.4 is the development target. The dispatcher uses short ordered `SELECT ... FOR UPDATE` transactions without `SKIP LOCKED`; concurrent dispatch, queue atomicity, and the idempotency collision path were exercised against a disposable MySQL 8.4.3 instance. Repeat compatibility checks against the actual staging and production server versions.

Use application-level enum validation and explicit transition checks. Enforce the JSON payload size and `VARCHAR` bounds before persistence. Restrict database access to the application and approved operations roles. Retention is specified below; the outbox is not an immutable audit log.

### Idempotency semantics

- Initial registration: derive a deterministic internal key from event type and newly created user ID, then HMAC it with the configured versioned idempotency secret. The unique constraint makes the initial logical event one-time per user while the same key version is used; retain that version and check it on registration transaction retries.
- Resend: accept an optional `Idempotency-Key` of 1-255 printable non-space ASCII characters; reject control characters and never silently normalize into a different key. HMAC `route + user_id + client_key` with a dedicated, versioned server secret. Persist only the 64-character hash and key version; never log or store the raw header. A repeated key for the same user and route returns the same generic response and reuses the existing event; it does not create another event. Distinct keys create distinct events. If no key is supplied, generate a fresh random internal key for that request, so each accepted resend is distinct. See the API contract for the implemented validation.
- Idempotency retention: a key can only deduplicate while its hash/tombstone remains stored. Proposed resend-key retention is 90 days, matching the proposed terminal-event retention window; after expiry the same key is treated as new. This window requires product/API approval. If keys must deduplicate indefinitely, retain a separate minimal key ledger indefinitely or for an explicitly approved longer period; deleting all evidence of a key cannot preserve indefinite deduplication.
- Key rotation: retain each HMAC secret version at least as long as all idempotency records created with it. New requests use the active version; for duplicate checks during rotation, compute candidate hashes using retained versions. Do not have old and new application versions concurrently write different hashes for the same client key: use a coordinated version switch (or stable deduplication secret), and verify dual-version lookup before rotating. Preserve/check the original registration key version for initial-event retries.
- Processing: use the outbox UUID as the queued job's event identity. Duplicate queue jobs for the same event must not cause concurrent processing.

## 2. Transaction and delivery flow

```mermaid
sequenceDiagram
    actor Client
    participant API as Registration API
    participant DB as MySQL transaction
    participant Dispatcher as Outbox dispatcher
    participant Queue as Database jobs queue
    participant Worker as Queue worker
    participant Mail as SMTP provider

    Client->>API: POST /api/v1/auth/register
    API->>DB: BEGIN
    API->>DB: Insert unverified user
    API->>DB: Insert first tenant
    API->>DB: Insert owner membership
    API->>DB: Insert pending outbox event
    API->>DB: COMMIT
    API-->>Client: 202 generic, no token
    Dispatcher->>DB: Claim eligible event with row lock
    Dispatcher->>DB: Insert job and mark queued in same transaction
    Dispatcher->>DB: COMMIT outbox state and jobs row atomically
    Queue->>Worker: Run ProcessEmailOutbox(event UUID)
    Worker->>DB: Claim event and set lease
    Worker->>DB: Load current user and verification state
    Worker->>Mail: Send email with newly generated signed URL
    Mail-->>Worker: Accepted or error
    Worker->>DB: Mark processed, retry pending, or terminally failed
```

### Registration transaction

Within one `DB::transaction`:

1. Insert the user with `email_verified_at = NULL`.
2. Insert the first tenant.
3. Insert the owner membership.
4. Insert an `email_verification_requested` outbox row with `pending` status and the initial idempotency key.
5. Commit all four records together.

Do not enqueue SMTP work before commit. If any step fails, the transaction rolls back user, tenant, membership, and outbox event. Return the existing generic response for duplicate addresses; do not create a second tenant or event. For other database errors, surface the failure through normal error handling and monitoring rather than returning a success-shaped response.

The outbox dispatcher runs independently (scheduled poller or supervised process) and is not required to complete before the API returns `202`. A post-commit wake-up may reduce latency, but the committed pending row remains the source of truth if the wake-up fails.

### Atomic database-queue dispatch

For the MVP database queue, require the outbox update and `jobs` insertion to use the same database connection and transaction. `config/queue.php` defines a dedicated `email-outbox` Database Queue connection with `after_commit = false` and `retry_after = 60`; the existing default database queue settings are unchanged. The dispatcher fails closed unless Laravel resolves both connections to the same `Connection` instance. `ProcessEmailOutbox` does not opt into per-job `afterCommit()` behavior.

If `after_commit` is enabled for this dispatch, the job insertion may be deferred until after the outbox transaction commits. That breaks atomicity: the row can say `queued` without a corresponding job if the process exits between commit and deferred insertion. Do not solve this by globally disabling after-commit behavior without checking other jobs; set/verify the intended behavior specifically for this database-queue dispatch. An integration test must prove insertion visibility and rollback behavior against the same MySQL connection. Verify the installed Laravel version and effective database connection resolution; matching server host alone does not prove that the queue uses the outbox transaction's connection.

The dispatcher:

1. Begin a short transaction.
2. Select one eligible pending row ordered by `available_at, id` with `FOR UPDATE`; repeat until the bounded limit is reached. No `SKIP LOCKED` assumption is made.
3. For each row, insert a queue job referencing only the outbox UUID, then atomically store its returned database queue row ID, increment `dispatch_attempts`, and set `status = queued` and `queued_at`.
4. Commit the queue insertion and outbox state together. Confirm Laravel queue insertion uses the same connection and participates in the active transaction.
5. If enqueue or update fails, roll back that event's dispatch transaction so it remains pending. In a separate short transaction, increment `dispatch_attempts`, write the fixed sanitized diagnostic `queue_dispatch_failed`, and set a full-jitter dispatch retry time (30 seconds initial, capped at 15 minutes). This diagnostic update is best-effort if the database itself is unavailable; the committed pending event remains discoverable when the database recovers. Dispatch attempts do not consume delivery attempts.

If a future queue backend is not on the same transactional database connection, this atomicity no longer holds. Keep the outbox as the source of truth and add a dispatcher reconciliation policy for stale `queued` events and missing jobs before using that backend.

### Worker and email delivery

`ProcessEmailOutbox` is the queued job that owns delivery attempts. Its serialized command contains only the outbox UUID. It must not queue a second `ShouldQueue` notification from inside itself. The worker calls `Notification::sendNow` so the existing notification and signed URL are rendered synchronously. Classified delivery failures persist the outbox retry/terminal state and acknowledge the queue job; ordinary SMTP failures do not create a conflicting Laravel retry count. Unexpected worker termination is recovered through queue redelivery and the outbox lease reconciler. Run workers with `--timeout=45 --tries=0`; `retry_after=60` allows broker redelivery while the 90-second lease prevents premature takeover.

At processing time:

1. Begin a short transaction and lock the event row.
2. Return without sending if it is terminal (`processed`, `failed`, or `cancelled`), not yet available, or another unexpired lease owns it.
3. If the user row is missing, acknowledge the orphan job as a no-op; the FK cascade means no outbox event remains to cancel.
4. If the user is already verified, mark the event `cancelled`, set `cancellation_reason = user_verified` and `cancelled_at`, and do not increment successful delivery metrics or set `processed_at`. A missing user after claim is also cancelled as `user_missing`; an FK cascade usually removes the event first.
5. Otherwise set `processing`, set `processing_started_at`, generate a new `lease_token`, set `lease_expires_at`, and increment `attempts`; commit the claim.
6. Load the current recipient email from the database, create a fresh signed URL at send time (60-minute expiry), and send through the configured mail transport. Do not persist the URL or email in outbox state/logs.
7. On provider acceptance, update to `processed`, set `processed_at`, clear lease fields and transient data. Do not describe this as confirmed inbox delivery.
8. On a retryable exception, sanitize the error, clear the lease, and set `pending` with a future `available_at`; when maximum attempts are exhausted, set terminal `failed` and `failed_at`.
9. Final state updates must compare the event ID, `processing` state, and lease token. A worker whose lease has been replaced must not overwrite the newer claim.

The outbox event/job is not an authentication credential and must never create a Sanctum token or change `email_verified_at`. Only the separate signed-link POST flow verifies the address; the user then logs in to obtain a token.

## 3. Processing lifecycle and reliability

```mermaid
stateDiagram-v2
    [*] --> pending: registration or resend committed
    pending --> queued: dispatcher and queue insert commit
    queued --> processing: worker claims event
    processing --> processed: provider accepts send
    processing --> pending: retryable failure / lease recovery
    processing --> failed: permanent failure / attempts exhausted
    processing --> cancelled: user already verified before send
    queued --> pending: stale dispatch reconciliation
    processing --> pending: expired lease recovery
```

User deletion removes the outbox row by FK cascade; it is not an outbox state transition. Any queued job referencing the now-missing UUID is acknowledged as a no-op by the worker.

### Concurrency protection

- Use database row locks for dispatcher selection and worker claims; no two active claims may own the same outbox event.
- The current implementation does not use `SKIP LOCKED`; validate the `FOR UPDATE` behavior and concurrent dispatcher transactions against the exact staging/production server version and isolation settings.
- Set a unique lease token for each worker claim and require it in all completion updates (fencing).
- Maintain the operational ordering `SMTP I/O timeout < worker timeout < database queue retry_after < lease duration` where the provider permits it. The configured SMTP `MAIL_TIMEOUT=20` is a transport I/O timeout, not a guaranteed hard total-send deadline. The 45-second worker timeout is the process bound; the dedicated database queue uses `retry_after=60` and the lease is 90 seconds. Verify actual runtime/supervisor behavior, provider latency, worker shutdown grace, and clock consistency before production.
- Configure the lease expiry from the database clock (UTC) where practical; otherwise require synchronized worker/database clocks and account for skew in the lease margin.
- Recover stale leases only after the configured expiry. If sends can exceed the lease, implement lease renewal or a longer bounded timeout before enabling concurrent processing.
- Duplicate queue jobs should observe an active lease or terminal state and exit without sending.

This prevents ordinary concurrent duplicate processing, but cannot eliminate a duplicate email if the provider accepts a message and the worker crashes before persisting `processed`. Email delivery is therefore at-least-once, not exactly-once.

### Retry policy

Final delivery retry decision:

- Maximum 8 delivery attempts per event.
- Exponential backoff starts at 30 seconds and doubles per attempt, capped at 6 hours. Apply full jitter by choosing a random delay from zero through the capped exponential delay; the 6-hour maximum remains a hard ceiling.
- Increment `attempts` when a worker successfully claims a delivery attempt, not when the dispatcher enqueues a job. After the eighth unsuccessful attempt, transition to terminal `failed`, set `failed_at`, retain a sanitized failure stage/code/summary, and alert.
- The classifier treats SMTP 4xx and HTTP 408/425/429/5xx as transient; SMTP 550/551/553, address-format errors, and HTTP 400/422 rejections as permanent recipient/message failures; other SMTP 5xx and non-retryable HTTP 4xx as configuration failures; and unclassified exceptions or unsupported outbox states as internal terminal failures. Provider mappings require validation against the actual mail provider. No raw exception messages or response bodies are persisted.
- Track dispatch attempts separately. Dispatcher/back-end failures must not consume the email-delivery attempt budget.
- Dispatch policy: keep the event `pending`, retry dispatch with a separate full-jitter backoff (initial 30 seconds, maximum 15 minutes), and log a sanitized error on failure. A configured threshold emits an error-level log after the cumulative dispatch-attempt count reaches five; it is not a consecutive-failure counter. Dispatch retry thresholds and alert ownership require operational approval. A database outage may prevent recording the attempt, but the committed event remains discoverable when the database recovers.
- On exhaustion, store a sanitized `error_summary`, set `failed_at`, and alert. Do not put raw SMTP/provider exceptions, message bodies, URLs, credentials, or addresses in logs.
- Keep Laravel queue redelivery settings consistent with worker timeout and database `retry_after`. The outbox owns delivery retry/backoff; broker retry recovers a crashed worker. A worker crash consumes the attempt if the event claim already incremented `attempts`; this prevents crash loops from bypassing the maximum.

### Recovery and monitoring

- Schedule `email-outbox:dispatch` and `email-outbox:recover` every minute. Both commands are bounded and safe to repeat. Recovery reconciles stale `queued` rows (older than five minutes by default) only if their stored queue job ID no longer exists, and expired `processing` leases only after their queue row is gone. It returns eligible events to `pending` or marks an exhausted lease failed. This avoids growing duplicate queue rows while workers are offline.
- Run `php artisan email-outbox:status --limit=20` to inspect status counts, due-pending age, aged queued records, expired leases, queue depth, and latest sanitized failure codes. It does not display addresses, payloads, verification URLs, or raw exception messages.
- Run a supervised worker with `php artisan queue:work email-outbox --queue=email-outbox --timeout=45 --tries=0`. If `EMAIL_OUTBOX_WORKER_TIMEOUT` changes, keep the worker's `--timeout` option synchronized; require `worker timeout < retry_after < lease duration`.
- Retry transient failures through `available_at`; terminal failures require an explicit operator retry or a new resend event, with audit/authorization controls in the operations runbook.
- Alert on oldest pending age, pending count, stale queued count, expired leases, dispatch failures, delivery failures, and retry exhaustion.
- Track counts and event UUIDs, not raw email addresses or signed links. Limit access to the outbox and restrict error summaries.
- Recovery must not mark users verified or issue tokens. A failed verification email is recovered by dispatching a new/retried delivery intent; the recipient must still confirm the signed link.

### Retention and cleanup

Proposed retention, subject to operational/privacy approval:

- Keep all terminal `processed`, `cancelled`, and `failed` outbox rows for a configurable 90 days after their corresponding terminal timestamp. This retains idempotency hashes for the same proposed 90-day resend deduplication window and provides a bounded operational recovery/diagnostic period.
- Cleanup is manually invoked in bounded batches (default 500); it is not scheduled. Delete only rows whose status is terminal, terminal timestamp is older than the cutoff, `queue_job_id`, `lease_token`, and `lease_expires_at` are null, and no active processing transition can own them. Use a short transaction and re-check the terminal state in the delete predicate.
- Never purge `pending`, `queued`, or `processing` events by age. They are delivery intent/source-of-truth. Alert and recover them; do not use retention cleanup as a stuck-event repair.
- Cleanup is not audit logging. If legal or security requirements require longer retention, store a separate approved audit record without secrets/PII rather than silently extending this operational outbox.
- If an event has a queued job when its terminal outbox row is eventually deleted, the job contains only the UUID. The worker must treat a missing outbox UUID as an acknowledged no-op and must not query by email, send mail, retry, or expose the missing event to a client. This safely handles orphaned queue rows created by user deletion or retention cleanup.

Cleanup is disabled by default and is not scheduled. To run it, first obtain approval for retention, set `EMAIL_OUTBOX_CLEANUP_ENABLED=true`, review the configured retention days and batch size, then explicitly run `php artisan email-outbox:prune --force`. The command deletes only bounded batches of terminal rows older than their terminal timestamp cutoff and with no lease. Never run cleanup as part of deployment.

The 90-day terminal/idempotency retention and post-expiry behavior require explicit approval. After the idempotency record is purged, reusing the same key is treated as a new request; indefinite deduplication would require a separately retained idempotency ledger.

## 4. Resend verification

`POST /api/v1/auth/email/verification-notification` keeps the same generic status and body for unknown, verified, and unverified addresses.

- Normalize and validate the email; preserve the existing email/IP rate limits.
- For an existing unverified user, lock/read the user in a short transaction and insert a pending outbox event. If the optional `Idempotency-Key` matches a retained key for that user and route, reuse the existing event; otherwise create one new event. Distinct keys always identify distinct resend intents.
- Hash the optional key with the dedicated versioned server secret and a route/user scope. Never store or log the raw header. A key replay for an unknown account creates no event; an account's existence must not be inferred from response content/status.
- If an account becomes verified before the worker claims it, the worker cancels the event with `user_verified`.
- Preserve one generic `202` response for unknown, verified, unverified, new-key, and replayed-key requests. Keep validation errors independent of account existence.
- Return the same response regardless of whether an event was inserted; do not make outbox identifiers or existence observable.
- For an existing unverified user, the transaction must not create operational access or alter tenant membership. Resend only creates delivery intent.
- For an unknown or already-verified user, insert no event and return the same response.
- Do not return outbox IDs, queue state, delivery state, or whether the account exists.
- Generate a new signed URL only when the worker sends the event.
- Keep duplicate resend abuse bounded by rate limits and monitor aggregate activity without logging raw addresses.

Generic content/status does not prove timing indistinguishability. Avoid account-specific response text and test for unintended response differences; treat timing side-channel analysis as separate security validation.

## 5. Failure scenarios

| Failure | Expected behavior |
|---|---|
| User/tenant/membership/outbox insertion fails | Entire registration transaction rolls back; no partial tenant owner or delivery intent remains. |
| Commit succeeds but dispatcher is unavailable | Registration remains `202`; pending intent remains durable and is picked up when dispatcher recovers. |
| Queue insert fails during atomic database dispatch | Dispatch transaction rolls back the queue insert and `queued` transition; event remains pending for retry and an operational diagnostic is emitted. |
| Queue job is duplicated | Worker sees terminal state or active lease and exits; only the current lease owner may finalize. |
| Worker crashes before send | Lease expires; recovery returns event to pending/requeue; attempt is counted according to the documented claim policy. |
| Provider rejects temporarily | Sanitized error is stored; event returns to pending with backoff until success or attempt exhaustion. |
| Provider accepts, worker crashes before marking processed | Recovery may send again. Duplicate mail is possible; exactly-once delivery is not claimed. |
| User verifies before queued message is sent | Worker observes current verified state and does not send stale verification mail; records a non-delivery terminal outcome. |
| User is deleted before a queued job starts | FK `ON DELETE CASCADE` removes the outbox event. The queued UUID becomes orphaned; the worker treats a missing event as a successful no-op and sends nothing. |
| User deletion races with an already-claimed send | A send already in progress may still reach the provider. The worker checks user/event state immediately before sending, but cannot atomically transact an external SMTP operation with user deletion. Record this as an at-least-once delivery race; do not claim cancellation of an in-flight SMTP request. |
| Terminal event reaches retention age while duplicate job exists | Cleanup deletes only terminal rows. The orphan job later finds no event and exits as a no-op without retry or send. |
| Maximum attempts reached | Event becomes failed, alert/runbook applies; user may request a new resend, subject to rate limits. |
| SMTP credentials/provider unavailable | Jobs retry only within policy, then fail visibly; fix configuration and use approved recovery, never log secrets. |

## 6. Security considerations

- Payload allowlist: schema version and non-sensitive template options only. Resolve recipient and current account state from the user row at send time.
- Never store a verification URL, signed query string, token, password, SMTP credential, rendered message, or raw provider response.
- Never store the email address or raw `Idempotency-Key`. Persist only the versioned HMAC digest for idempotency; use the outbox UUID for logs and correlation.
- Generate the signed URL immediately before sending, use the configured public HTTPS URL and stable `APP_KEY`, and retain the existing 60-minute expiry.
- Do not log email addresses or raw request headers containing idempotency keys. If correlation is required, use the outbox UUID; keep provider diagnostics sanitized and access-controlled. Configure production mail/queue logging so message bodies, recipients, credentials, and signed links are not emitted.
- Restrict SELECT/UPDATE access to the outbox to application roles and authorized operators. Do not expose it through tenant APIs or client responses.
- Use bounded payload and error lengths to prevent storage abuse. Validate event type, state transitions, and idempotency input server-side.
- Outbox processing is not account activation. It cannot modify verification state or create/return Sanctum tokens.
- Keep existing resend/login rate limits and tenant membership checks. Add tests proving verified middleware and tenant isolation remain unchanged.
- Define retention and deletion behavior. The proposed user FK cascades pending/retained outbox rows on user deletion; the table must not be used as audit history.

## 7. Test plan

Run transactional and locking tests against the target MySQL version in isolated CI/staging. SQLite in-memory tests are useful for basic persistence but do not prove MySQL row-locking or `SKIP LOCKED` semantics.

| Test | Expected result |
|---|---|
| Atomic registration transaction | User, tenant, owner membership, and one outbox event commit together. |
| Registration rollback | Inject failure after each dependent insert, including outbox insertion; no partial user, tenant, membership, or event remains. |
| Outbox creation | New registration creates one pending event with the expected type, user reference, minimal payload, and no secret fields. |
| Existing-email registration | Generic `202`; no second user/tenant/membership/initial event; no implicit resend. |
| Initial registration idempotency | Concurrent/retried registration cannot create more than one initial event per newly created user; unique digest handles collision/race. |
| Resend idempotency replay | Same optional key for the same user/route reuses the event within the approved retention window; response remains generic. |
| Distinct resend keys | Distinct keys create distinct events; omission creates a fresh internal key per request. |
| Idempotency secret rotation | Existing keys are checked using their stored key version; old secrets remain available through the dedupe retention period. |
| Idempotency expiry | After approved key retention, the same key follows documented expiry behavior; no unbounded dedupe claim is made after its hash is deleted. |
| Resend behavior | Unknown, verified, and unverified requests share status/body; only an unverified existing user gets a new event. |
| Concurrent dispatch | Multiple dispatcher processes claim distinct eligible events; no event is lost or simultaneously owned. |
| Concurrent worker processing | Two jobs for one event do not send concurrently; stale lease token cannot finalize a newer claim. |
| Atomic queue dispatch | With Laravel Database Queue, same DB connection, and effective `after_commit=false` for dispatcher dispatch, queue insert and `queued` state commit or roll back together. Verify the job does not opt into after-commit dispatch. |
| After-commit regression | Demonstrate that enabling `after_commit` or per-job `afterCommit()` breaks the required insertion-in-transaction invariant; deployment config test fails closed if the effective settings drift. |
| Dispatch failure | Queue insertion failure leaves the event retryable and does not claim delivery success. |
| Retry/backoff | Retryable provider failure increments delivery attempts and schedules exponential delay starting at 30 seconds, full jitter, hard cap 6 hours. |
| Maximum attempts | Exhaustion marks terminal failure once and triggers an observable failure signal. |
| Dispatch versus delivery attempts | Dispatcher failures increment only `dispatch_attempts`; only claimed mail sends increment `attempts`. |
| Permanent failure | Invalid/permanent provider error follows the approved terminal or limited-retry policy and stores only sanitized diagnostics. |
| Worker crash/lease recovery | Expired processing and stale queued work are discovered and safely re-dispatched; exhausted processing leases become terminal failures. |
| Timeout ordering | The application enforces `worker timeout < queue retry_after < lease duration`. `MAIL_TIMEOUT` is a transport I/O timeout, not a hard total-send deadline; verify provider, supervisor, and worker-termination behavior in the target runtime. |
| Provider accepted then worker crash | Document and test expected at-least-once behavior; duplicate message is possible, but outbox state remains recoverable. |
| Recovery procedure | Operator retry/new resend creates a traceable new attempt without changing `email_verified_at` or issuing a token. |
| Cancellation on verified account | A user verified before claim produces `cancelled`, `cancellation_reason=user_verified`, no `processed_at`, no sent notification, and no success metric. |
| User deletion/orphan job | FK cascade removes outbox row; a queued job with unknown UUID exits successfully without email, retries, or user lookup by email. |
| Retention cleanup | Only terminal rows older than retention are deleted in bounded batches; pending/queued/processing rows remain. |
| URL/PII secrecy | Outbox payload, app logs, failed-job records, and error summaries contain no signed URL, raw key, password, SMTP credential, or email address. |
| Tenant isolation regression | Unverified users remain blocked from tenant routes; verified users see only their own memberships; outbox IDs/data are never exposed. |
| CSRF/signed URL regression | Confirmation still requires valid signed URL, expiry, email hash, and CSRF-protected POST; GET does not verify. |

## 8. Implementation and validation status

- Implemented in application code: outbox writer integration, bounded transactional database-queue dispatcher, UUID-only job command, synchronous verification notification delivery, lease/fencing, retry classification, bounded recovery/status/cleanup commands, scheduler entries, and lifecycle documentation.
- An additive migration adds nullable `queue_job_id` and `(status, queued_at, id)` for efficient recovery; the existing outbox migration remains unchanged. Apply migrations only after separate deployment approval.
- The default SQLite `:memory:` suite covers the lifecycle, transactional rollback, payload secrecy, error categories, retry/exhaustion, recovery, fencing, signed URL, and terminal cleanup. The separately invoked MySQL integration suite covers schema/transaction behavior, concurrency, and Mailpit delivery.
- Phase 1.4D passed on a fresh disposable MySQL 8.4.3 instance bound to `127.0.0.1:3307`, using a unique datadir, schema-scoped account, and guard row: 6 integration tests and 181 assertions passed. Coverage includes migration rollback/re-apply, schema/FK/index checks, atomic Database Queue rollback, two concurrent dispatchers, idempotency conflict recovery under `REPEATABLE READ`, failure transitions, lease recovery/fencing, and an actual one-shot queue worker.
- The worker-to-mail integration used Mailpit v1.22.3. A synthetic verification email was received by the local sink; the signed URL's 60-minute expiry, GET-without-verification, POST verification, tenant access gate, and duplicate-job behavior were checked.
- At the Phase 1.4D validation, the default SQLite `:memory:` suite passed on PHP 8.4.24 with `pdo_sqlite`: 56 tests and 306 assertions. In the Phase 1.5 audit, the expanded suite passed with 57 tests and 309 assertions, including the unknown-user login hash-check regression. PHP 8.5.11 in this environment has no `pdo_sqlite`; the explicit MySQL integration suite ran on PHP 8.5.11.
- Local disposable MySQL and SQLite tests do not establish production queue wiring, provider-specific SMTP/TLS/authentication and exception mapping, forced worker termination during an in-flight SMTP exchange, a deployed Supervisor/process manager, or production monitoring and alerting.
- No development, staging, or production database was migrated or modified, no real recipient or commercial provider was used, and Phase 2 was not started. Production/staging migration, retention approval, provider configuration, alert ownership, and production readiness remain separate approval gates.

## 9. MySQL staging validation checklist

Use an isolated, disposable MySQL database with no production data. MySQL 8.4.3 behavior listed in Section 8 has been exercised locally; repeat compatibility checks against the actual staging and production server versions instead of inferring compatibility from local tests.

- Record server version, SQL mode, character set/collation, transaction isolation, timezone, connection names, and storage engines.
- Apply all reviewed Phase 1/outbox migrations only in a disposable staging database after separate authorization. Confirm Laravel UUID column representation, exact bigint FK compatibility to `users.id`, `queue_job_id` compatibility with `jobs.id`, JSON behavior, index definitions/length, composite uniqueness, InnoDB engine, and reversible `down()` on disposable data.
- Check `SHOW CREATE TABLE` and `information_schema` to confirm generated schema, FK cascade, index order, and UTC storage expectations.
- Validate the current `SELECT ... FOR UPDATE` dispatcher behavior and simultaneous dispatchers on the actual target database using independent connections.
- Verify the dedicated `email-outbox` queue connection resolves to the same Laravel DB connection as the outbox, retains `after_commit=false`, and inserts/rolls back the `jobs` row and `queue_job_id` reference with the outbox transaction.
- Run concurrent registration, duplicate idempotency, multi-dispatcher, duplicate job, lease expiry, worker crash, and retention tests using independent MySQL connections.
- Validate timeout settings and forced worker termination under SMTP/provider latency/failure simulation; verify the 8-attempt budget and full-jitter delay bounds.
- Test cascade deletion with a queued orphan job; worker must acknowledge no-op without sending or retrying.
- Verify retained terminal idempotency hashes deduplicate requests for the approved window and cleanup never deletes pending/queued/processing rows.
- Test staging mail only with a sink/test recipient. Do not send real customer email during infrastructure validation.
- Capture schema/test evidence and operational owner sign-off before production deployment approval.

## 10. Deployment and rollback considerations

### Deployment order

1. Back up the target database and verify restoration procedure.
2. Reconcile actual migration state/schema read-only; do not infer applied state from migration files or this local test run.
3. In an approved release window, apply reviewed Phase 1 migrations, the outbox migration, and its additive queue-reference/index migration before deploying code that writes to `email_outbox`.
4. Deploy code with dispatcher/worker disabled or safely idle until schema, shared database queue, and configuration are verified.
5. Start supervised dispatcher and workers; verify pending age, queue processing, failures, SMTP delivery to a test mailbox, and alarms.
6. Enable public registration only after client compatibility, existing-user communications, verified-account inventory, and recovery procedures are approved.

### Rollback

- Prefer application rollback while leaving additive tables and data in place. Old code must not write new outbox records; pending outbox work must be paused/handled deliberately before reverting to code that bypasses it.
- If rolling back application code, leave the additive `queue_job_id` column and index in place. Roll back that migration only after the new dispatcher and workers are stopped and under a separately approved data-preserving recovery plan.
- Do not automatically run `down()` on production: it deletes outbox rows and loses pending delivery intent/idempotency records. Migration rollback is for disposable staging or a separately approved data-preserving recovery plan.
- Pause dispatcher/worker before schema rollback. Inspect pending/queued/processing/terminal counts and queued jobs; do not drop a table while jobs may reference its UUID.
- If a migration itself must be reversed in production, require explicit approval, backup/restore plan, queue drain, and proof that no delivery intents will be silently lost. A forward-fix is generally safer.
- Keep authentication/email-verification contract unchanged through rollback: registration remains generic `202`, no token before verification, and verified login is required. Never restore legacy pre-verification token issuance as a rollback shortcut.
- On recovery, restart dispatcher from durable pending rows, reconcile stale queued/leases, and verify no unintended email or tenant access was produced.

The transactional outbox reduces enqueue-after-commit loss only when account data and outbox row share one transaction. Atomic outbox-to-queue dispatch additionally requires Laravel Database Queue to insert into `jobs` using the same active transaction/connection with the effective after-commit behavior described above.

## Decisions requiring human approval

Decisions already fixed for implementation:

- MySQL 8.4 is the development target; production/staging must be verified separately.
- Laravel Database Queue is used; outbox update and `jobs` insert share one connection/transaction, with after-commit behavior explicitly verified.
- Delivery attempts are capped at 8; backoff starts at 30 seconds, doubles, caps at 6 hours, and uses bounded random jitter.
- Initial registration creates one logical event per new user.
- Resend supports optional `Idempotency-Key`; same retained key deduplicates, distinct keys create distinct events, and raw keys are never stored.
- A user already verified before send causes `cancelled` with an internal reason; it is not counted as delivered.
- User-linked outbox rows use `cascadeOnDelete`; outbox is not an audit log.
- Concurrent `FOR UPDATE` behavior was exercised against the disposable MySQL 8.4.3 target; repeat it on staging/production. The implementation deliberately does not depend on `SKIP LOCKED`.

Human approval/operational validation still required:

- Approve 90-day terminal-event/idempotency-hash retention, cleanup schedule, and post-expiry key behavior; choose another period if policy requires it.
- Approve dedicated HMAC secret storage, key version/rotation and overlap procedure.
- Approve dispatch retry behavior (pending with 30-second initial/capped 15-minute full-jitter backoff, cumulative attempt threshold logging, no delivery-attempt consumption) and alert ownership.
- Validate the configured SMTP I/O timeout of 20s, worker timeout of 45s, database queue `retry_after` of 60s, and lease of 90s with the actual SMTP provider, worker supervisor/runtime, and production latency. SMTP transport timeout is not a guaranteed total-send deadline.
- Approve provider-specific retryable/permanent error classification, monitoring thresholds, alert ownership, and operator retry permissions.
- Confirm production/staging MySQL versions, schema state, and exact database connection/transaction wiring for Laravel Database Queue; disposable local validation does not establish those deployment properties.
- Approve any existing-user outbox backfill; default design does not bulk-backfill. Existing unverified users obtain delivery intent through the generic resend flow.

The Phase 1 outbox implementation and disposable MySQL validation are complete as described above. Production/staging deployment remains gated on the approvals and environment-specific checks in this document and the [release-readiness checklist](../development/phase-1-release-readiness.md). Phase 2 is not part of this specification and has not started.
