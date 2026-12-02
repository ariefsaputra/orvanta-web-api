# Email verification security

## Flow

1. `POST /api/v1/auth/register` creates a new user, first tenant, owner membership, and email outbox event in one transaction. It returns a generic `202 Accepted` response without a Sanctum token.
2. Registration for an already-used email returns the same response and does not create another event. `POST /api/v1/auth/email/verification-notification` provides a separate, rate-limited resend flow with the same response for unknown, verified, and unverified addresses. Resend may use `Idempotency-Key`; only its versioned HMAC digest is persisted.
3. A bounded dispatcher atomically moves eligible events to the dedicated Laravel Database Queue. The worker claims each event with a short lease and fencing token, checks the current user state, and sends synchronously through the existing notification without creating a nested notification job.
4. The worker creates a fresh absolute Laravel signed URL at send time. It expires in 60 minutes; its route contains the user ID and a hash of the current email address, and the signature uses `APP_KEY`.
5. GET displays a confirmation page without changing account state. The user must submit the CSRF-protected POST form. The POST rechecks signature, expiry, user, and email hash, then updates `email_verified_at` only if still null.
6. After confirmation, the user signs in normally to receive an expiring Sanctum token. Verification URLs are not accepted as API tokens.
7. Tenant APIs require Sanctum authentication and Laravel's `verified` middleware before existing tenant membership checks.

## Endpoints and limits

- `POST /api/v1/auth/register`: registration throttle; generic response prevents account enumeration.
- `POST /api/v1/auth/login`: unknown, incorrect-password, and unverified accounts receive the same generic `401`; unknown accounts use a dummy password-hash check to reduce timing differences. This does not guarantee identical execution time across different stored hash algorithms or costs.
- `POST /api/v1/auth/email/verification-notification`: three requests per minute per HMAC-normalized email and ten per minute per IP.
- `GET|POST /email/verify/{id}/{hash}`: signed and limited to ten requests per minute per IP. GET only renders confirmation; POST is CSRF-protected.
- Invalid or expired signed URLs and mismatched email hashes are rejected. Reusing an already-consumed valid URL returns `409`.

No separate verification-token table is required. The `email_outbox` table stores delivery intent, not verification credentials. The existing nullable `users.email_verified_at` column is used. Verification sets it once and dispatches Laravel's `Verified` event.

## Deployment requirements and residual risks

- Configure a trusted production `APP_URL` and `APP_KEY`; signed links must be generated with the externally reachable HTTPS URL.
- Configure `EMAIL_OUTBOX_IDEMPOTENCY_KEYS` as a JSON object mapping versions (`1`–`255`) to secrets of at least 32 bytes, and set `EMAIL_OUTBOX_IDEMPOTENCY_ACTIVE_KEY_VERSION` to a configured version. Invalid JSON, non-object data, invalid versions, non-string values, empty values, and secrets shorter than 32 bytes are rejected; configuration errors do not include or log secret values. Keep keys in the deployment secret manager and retain previous versions throughout the idempotency retention period. The empty `.env.example` value intentionally fails closed until an actual secret is provisioned.
- HMAC key rotation is coordinated: prepare the new secret on every instance while retaining the old secret; coordinate the active-version switch so concurrent writers do not use different active versions; confirm all instances run the same active version; then retain the old secret for the full deduplication retention window before removal. Do not run mixed active versions concurrently.
- Configure a production mail transport and supervised queue worker explicitly. Development defaults to the in-memory `array` mailer; the worker refuses `log` mailers because they can expose signed verification URLs in application logs. No SMTP credentials are included in the repository.
- Run `php artisan email-outbox:dispatch`, `php artisan email-outbox:recover`, and `php artisan email-outbox:status` for bounded dispatch, lease reconciliation, and sanitized operational diagnostics. The dispatcher and recovery command are scheduled every minute; the scheduler and workers must be supervised. Run the worker with `php artisan queue:work email-outbox --queue=email-outbox --timeout=45 --tries=0`. The job payload carries only the outbox UUID.
- Retryable provider/network failures use full-jitter exponential backoff from 30 seconds up to 6 hours, with at most eight claimed sends. Permanent recipient, configuration, and internal failures are terminal and store only sanitized category codes. Delivery is at-least-once; provider acceptance followed by a worker crash can cause duplicate mail.
- SMTP `MAIL_TIMEOUT=20` configures the Symfony transport's I/O timeout; it is not guaranteed to be a hard total-send deadline. The 45-second worker timeout is the process bound and requires a production runtime/supervisor that enforces it. The 60-second queue `retry_after` and 90-second lease must be verified with the production worker and provider.
- Terminal retention defaults to a proposed 90 days and requires operational approval. Cleanup is disabled by default, is never scheduled, and requires both `EMAIL_OUTBOX_CLEANUP_ENABLED=true` and an explicit `--force` invocation of `email-outbox:prune`. It deletes only bounded batches of terminal, unleased records.
- The signed link is a short-lived bearer capability to confirm the addressed email. Users should not forward it. GET does not consume it, but a person who obtains the URL can submit its confirmation form before expiry.
- Login and resend are throttled, but rate limiting depends on a shared cache store when the application runs on multiple instances.
- Existing accounts remain unverified until their owner completes the new verification flow. Existing bearer tokens do not bypass the `verified` middleware on tenant endpoints.
- The outbox event is part of the account transaction, so an event insert failure rolls back account, tenant, and membership creation. The queue insertion is atomic with the `queued` transition only when the dedicated database queue uses the same Laravel DB connection and `after_commit=false`. SQLite feature tests alone do not establish MySQL locking or concurrency behavior; Phase 1.4D exercised these paths against disposable MySQL 8.4.3. Repeat validation on the actual staging/production versions and configuration.
