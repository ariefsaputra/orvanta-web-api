# Phase 1 Product and API Contract Decisions

Status: Phase 1 product/API contract reference. The registration and email-verification contract is implemented; external client inventory and production deployment approvals remain release gates. This document does not authorize persistent migrations or Phase 2 work.

## 1. Registration API contract

The approved registration contract is:

- `POST /api/v1/auth/register`
- New and already-registered email addresses receive the same generic `202 Accepted` response.
- The response does not return user details, tenant details, or an access token.
- Registration never issues an operational access token. The user must verify email ownership and then call `POST /api/v1/auth/login` to obtain a Sanctum token.
- `device_name` remains accepted in the registration request for request-shape compatibility, but is used only during login when a token is issued.
- Invalid request data continues to return validation errors; the generic response applies to valid registration requests and must not reveal whether the email exists.
- Duplicate registration does not create another user, tenant, or membership and does not implicitly resend verification. Use `POST /api/v1/auth/email/verification-notification`.

The response is currently:

```json
{
  "message": "If registration can be completed for this email, verification instructions will be sent."
}
```

Changing the response to the legacy `201 Created` with a token is not an allowed compatibility fallback because that would enable unverified operational access.

### Consumer inventory

A repository-wide search found registration references only in:

- Server route: `routes/api.php`.
- Authentication and verification feature tests under `tests/Feature/`.
- The API contract document: `docs/api/v1-authentication.md`.

No mobile application, admin application, or other API client implementation was found in the repository. This does not establish that no external consumers exist. Before release, the product/API owner must inventory deployed clients, partner integrations, and any separately maintained applications.

### Client migration guidance

1. Update clients to treat `202` as “registration accepted for processing,” not as authenticated state.
2. Do not expect `data.token`, `data.user`, or `data.tenant` from registration.
3. Show a neutral instruction to check the email and provide a resend action.
4. On link confirmation, direct the user to sign in; then store the token returned by login using the client platform's secure storage.
5. Handle `401 Invalid credentials.` for unverified and invalid credentials without exposing account state.
6. Release compatible clients before or in coordination with backend rollout. If an external consumer cannot upgrade, obtain an explicit versioning/cutover decision; do not restore pre-verification token issuance.

## 2. Existing user transition policy

### Verified accounts

- Preserve existing `email_verified_at` values and account data.
- Existing tokens remain subject to their normal expiry and revocation behavior.
- Verified users continue to authenticate and access tenant endpoints subject to Sanctum and membership checks.
- Do not force a second verification solely because of this rollout unless a separate security incident or product decision requires it.

### Unverified accounts

- Accounts with `email_verified_at IS NULL` cannot obtain a new login token and are rejected by verified tenant middleware.
- Do not bulk-mark these accounts as verified; that would bypass the email ownership check.
- Users must request a verification email through the resend endpoint and complete the signed confirmation flow.
- Existing tenant, membership, password, and profile data remain in place while verification is pending.

### Existing active tokens

- Do not mass-revoke tokens as part of email-verification rollout.
- Existing tokens belonging to verified users retain normal expiration and logout behavior.
- Existing tokens belonging to unverified users may still authenticate routes that require only `auth:sanctum` (for example `/auth/me` and logout), but must not grant access to tenant endpoints protected by `verified`.
- Communicate this distinction. If business policy later requires revoking such tokens, treat it as a separate approved operation with an audited, reversible rollout plan.

### Communication and recovery

Before rollout, notify users that email verification is required, explain the sign-in impact, provide instructions for resend and link confirmation, state the link expiry, and identify a support channel.

Recovery procedure:

1. User requests resend using the normalized account email.
2. The endpoint returns its generic response regardless of account state.
3. If the account exists and is unverified, the application records/queues a verification delivery intent.
4. User opens the signed link within 60 minutes and explicitly confirms ownership.
5. User signs in to obtain a new operational token.
6. If delivery fails, support/operators use delivery and queue monitoring to diagnose and retry; support must not mark the user verified manually without an approved identity-verification process.

### Read-only account inventory query

Run this aggregate query against the intended deployment database using a read-only database account before rollout. It returns counts only and does not select email addresses or change data:

```sql
SELECT
    COUNT(*) AS total_users,
    COALESCE(SUM(CASE WHEN email_verified_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS verified_users,
    COALESCE(SUM(CASE WHEN email_verified_at IS NULL THEN 1 ELSE 0 END), 0) AS unverified_users
FROM users;
```

The query was run read-only against the then-configured local database on 2026-11-09 and returned zero users. That dated local result is not current inventory and must not be used as an estimate for staging or production. No staging or production inventory is available in this repository; run the query against the intended deployment target with a read-only account before rollout. Phase 1.4D migrations were exercised only against a disposable MySQL instance; this does not establish migration state on any persistent database.

## 3. Email delivery architecture

The implemented design writes a verification delivery intent in the same transaction as the user, tenant, and membership. A separate dispatcher atomically enqueues the outbox UUID on Laravel Database Queue, and the worker sends the notification synchronously. Queue insertion and provider delivery remain separate failure points and are handled by outbox retry and recovery.

The table below preserves the original architecture comparison. Direct queued notification is not the selected implementation.

| Consideration | Direct queued notification (not selected) | Transactional outbox (selected and implemented) |
|---|---|---|
| Registration flow | Commit user/tenant/membership, then enqueue notification | Commit user/tenant/membership and an outbox delivery-intent row in the same DB transaction |
| Reliability | If enqueue fails after commit, account exists without a queued message. A duplicate registration does not resend; the user must find and use the explicit resend endpoint. | The delivery intent is durable whenever account creation commits. A worker/dispatcher can retry enqueue and delivery independently. |
| Delivery guarantee | At-least-once only after successful queue insertion; mail-provider acceptance/delivery is not guaranteed. | Durable intent and at-least-once processing when dispatcher/worker retries are operational; still does not guarantee inbox delivery. |
| Failure recovery | Retry via resend, plus queue/provider monitoring. Enqueue errors must be surfaced and observed; do not silently return success when the intent was not stored. | Retry pending outbox entries, monitor their age/status, and dead-letter or alert after configured attempts. Resend can create a new intent under deduplication rules. |
| Complexity | Lowest; uses the existing Laravel notification and database queue. | Higher; requires an outbox schema, transactional write, dispatcher/worker, row lifecycle, idempotency, retention, and operational monitoring. |
| Migration impact | No additional migration beyond the three existing Phase 1 migrations. | Requires at least one additional migration for the outbox table and its indexes. |

### Selected implementation and validation

Verification is the gate to account access; the outbox makes account creation and delivery intent atomic without making SMTP part of the database transaction. Delivery is asynchronous and at-least-once, not exactly-once. Monitor pending/old/failed outbox entries and provider failures; users may request a separate resend.

The disposable MySQL 8.4.3 integration run and Mailpit result are recorded in [the outbox lifecycle reference](phase-1-transactional-outbox.md) and [the operations runbook](../development/email-outbox-operations.md). These local validations are not production-readiness evidence.

## 4. Migration impact

Phase 1 schema changes are represented by these migrations:

- `2026_11_09_065525_create_personal_access_tokens_table.php`
- `2026_11_09_065737_create_tenants_table.php`
- `2026_11_09_065841_create_tenant_memberships_table.php`
- `2026_11_09_193100_create_email_outbox_table.php`
- `2026_11_09_224530_add_queue_job_reference_and_queue_status_index_to_email_outbox_table.php`

All application migrations, including the outbox additions, were exercised on the disposable MySQL 8.4.3 test instance. No migration was run on a persistent database during Phase 1.4D or this audit. Reconcile the actual target migration state read-only and obtain a reviewed deployment window, backup, and restore plan before applying migrations to staging or production.

No data migration is required merely to preserve existing `email_verified_at` values. User inventory remains a read-only pre-rollout gate.

## 5. Acceptance criteria

Phase 1 product/API decisions are ready for sign-off when:

- Product/API owners approve the `202` generic registration contract and explicitly reject token issuance before verification.
- All deployed/external API consumers are inventoried and have an approved upgrade or cutover plan.
- The production user inventory has verified/unverified counts from the read-only query above.
- Existing-user communication and resend/support recovery procedures are approved; no account is silently marked verified or mass-revoked.
- The transactional outbox implementation and its retry/recovery design are included in the Phase 1 deployment plan.
- Repeat migration, schema, queue-transaction, and concurrency validation against the actual staging/production MySQL versions without using production data in tests.
- CSRF enforcement, signed-link expiry/replay/tampering, generic registration/login/resend behavior, queue enqueue/delivery failures, rate limits, and tenant isolation are covered by applicable automated and staging tests.
- Production email transport, HTTPS application URL, stable `APP_KEY`, supervised workers, retry/failed-job handling, and delivery/backlog alerts are verified.
- The full existing automated test suite passes and deployment owners record explicit sign-off.

Until these criteria are met, Phase 1 remains implemented but not cleared for deployment sign-off. Phase 2 is not part of this plan.
