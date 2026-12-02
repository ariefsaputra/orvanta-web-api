# Phase 3 — Employee Invitation and Account-Link Flow

Status: implementation reference for the employee invitation/account-linking slice. Its routes, additive migrations, services, worker, and focused tests are implemented. Schedule & Shift Management is implemented separately; attendance occurrences and clocking remain design-only.

## Invariants

- One active employee has at most one active employee account link. One user has at most one active employee link per tenant.
- Every linked user has a verified email, an active `employee` membership, and an active user account.
- Invitation email is read from the same-tenant HR Core employee record. It is a delivery destination, not proof of identity.
- No invitation, registration, or email match grants tenant access. The only membership/link creation point is successful authenticated acceptance.
- `owner` membership cannot be changed to `employee`; owners cannot use employee self-service attendance in this MVP.
- No email enumeration: public registration has generic behavior for unknown, existing, disabled, expired, cancelled, and invalid invitation states.
- Attendance, invitation, membership, and link history is retained when access is revoked or an account is disabled.

## Invitation lifetime and resend policy

- Each issued invitation expires exactly 72 hours after its delivery intent is committed, using UTC database time.
- The initial delivery is not counted as a resend. The tenant+employee pair may have at most 3 subsequent resend/reinvite intents in any rolling 24-hour window. A resend or a new invitation after cancellation/expiry/revocation consumes the allowance; cancelling or replacing an invitation does not reset it.
- Enforce a minimum 60-second cooldown between any committed delivery intents (initial, resend, or reinvite) for the tenant+employee pair.
- Cooldown/quota scope is tenant+employee, independent of owner account, client IP, account existence, invitation UUID, or token version. This prevents IP rotation and creation/cancellation of new invitation IDs from bypassing the policy.
- Add supplemental shared-cache throttles per owner/user and source IP. These only reduce abuse; they do not replace database enforcement.
- Lock the tenant-scoped employee row before reading/updating pending invitations or resend history. Under that lock, expire an overdue pending invitation, check active-link/membership state, enforce cooldown/quota from append-only delivery events, and create/rotate the invitation plus outbox intent. Concurrent writers serialize; the losing request receives `409` for duplicate pending state or `429` with `Retry-After` for cooldown/quota.
- After acquiring the employee lock, cooldown and rolling-quota event queries use locking current reads. This is required under MySQL `REPEATABLE READ` so a transaction that read the invitation before waiting cannot use a stale snapshot to miss a newly committed delivery intent.
- Count a delivery intent when committed, regardless of provider success. Repeated provider failures do not allow unlimited resend requests.
- An expired invitation is terminal. The resend endpoint returns `409 INVITATION_EXPIRED`; an owner may issue a new invitation, subject to the same rolling allowance and cooldown.

## Invitation state machine

```text
new -> pending(token_version=1, expires_at=created_at+72h)
pending -> pending(token_version+1, expires_at=now+72h)  [resend]
pending -> accepted                                  [verified acceptance]
pending -> cancelled                                 [owner cancellation]
pending -> expired                                   [expiry/reconciliation]
```

`accepted`, `cancelled`, and `expired` are terminal. Every state transition and delivery intent is recorded in append-only invitation audit events. At most one pending invitation may exist per tenant+employee; MySQL uniqueness on a generated pending employee key supplements the employee-row lock. If a pending invitation is overdue, the transaction marks it expired before creating a replacement.

## Account cases

### New email/account

The public invite-registration operation requires the invitation capability and password confirmation. It derives email from the invitation/HR Core employee; the caller cannot supply another address. It creates a password-hashed, unverified user and a normal Phase 1 email-verification outbox event in one transaction. It creates no tenant, membership, account link, Sanctum token, or attendance access. The response is generic `202`.

The new user completes Phase 1 email verification, signs in normally, and posts the invitation capability to acceptance. Registration is invite-specific and must not invoke Phase 1 public owner registration.

### Email already belongs to an account

The operation does not create, rename, modify, disable, or link an existing account. It returns the same generic response as new registration. A verified account owner signs in and accepts. An unverified account owner completes the existing verification flow and then signs in. An account with a different normalized email, even if it is in the same tenant, cannot accept; account forwarding does not transfer the invitation.

An owner membership is rejected for employee linking without downgrade. A non-owner membership in the invited tenant may be converted to `employee` only in the acceptance transaction. Membership in other tenants is unaffected. A disabled account cannot sign in or accept; reactivation retains existing account/link/history state and does not reset invitation quotas.

## Capability and key rotation

The invitation capability is an HMAC-SHA-256 signature over a canonical payload containing purpose, invitation UUID, tenant UUID, current token version, UTC expiry, and signing-key version. Use a dedicated versioned signing-key ring, separate from the versioned HMAC key ring used for normalized email digests and separate from `APP_KEY`.

Acceptance verifies:

1. invitation and tenant identifiers match the path/payload;
2. signature is valid using the referenced signing-key version and constant-time comparison;
3. token version equals the current invitation version;
4. expiry has not passed and invitation is still pending;
5. authenticated account is active and email-verified;
6. normalized user email matches the current employee email and its invitation digest;
7. employee is active, not archived, and has no conflicting active link;
8. tenant context is the invitation's tenant, derived from the validated invitation capability for this endpoint only.

The outbox stores only invitation ID/version, not recipient email, signature, capability, or URL. The delivery worker generates a fresh signed URL at send time. Resend increments the token version and signs with the currently active signing-key version. Email digest key version stays attached to the invitation so the worker/acceptance can compare the current HR email. Keep old digest/signing keys until no live invitation, delivery deduplication reference, outbox event/job/lease/retry, or accepted audit workflow can require them. Key removal requires a retention scan and controlled rollout.

## Transactional outbox and worker

Invitation, initial delivery intent, and audit event commit atomically. Resend atomically rotates token version/expiry, records the delivery intent/audit event, and supersedes prior pending deliveries. Cancellation atomically marks the invitation terminal, writes its audit event, and cancels pending outbox work. The dedicated invitation outbox follows Phase 1 lifecycle patterns (bounded dispatch, leases/fencing, retry/backoff, recovery, sanitized diagnostics); Phase 1's user-bound verification outbox remains unchanged.

Before delivery, the worker reloads/locks the invitation and employee and verifies pending status, current token/delivery version, unexpired 72-hour expiry, active employee, and email digest match. It must not send a message for an invitation already cancelled, accepted, expired, superseded, or invalidated by an employee email change. It resolves the recipient from the current HR Core email only after digest verification.

Delivery remains at-least-once. A provider may accept a message just as an owner cancels/resends, so an already in-flight message may arrive later; its signed link is inert because acceptance rechecks status, version, expiry, email digest, and single-use state. No design can retract an email already accepted by a provider.

## Acceptance, serialization, and idempotent retry

Acceptance runs in one MySQL transaction and locks in a stable order: employee row; invitation row; user row; tenant-membership row; employee-link row. Revalidate every capability and lifecycle rule under lock. Then create/reactivate exactly one active membership with role `employee`, create exactly one active employee link, set invitation to `accepted` with claimant and timestamp, append audit events, and commit. Any failure rolls back every mutation.

The `tenant_memberships` primary key `(tenant_id, user_id)` prevents duplicate membership. A unique generated active employee key and active user key prevent duplicate links; the service also checks effective intervals. The invitation's generated pending key prevents two pending invitations for one employee. Unique outbox `(invitation_id, delivery_version)` prevents duplicate delivery intent for one version.

Two concurrent acceptances serialize on employee/invitation locks. Only one can transition pending to accepted. A retry from the same user returns the accepted invitation resource while the accepted membership/link remain active, without repeating writes; a different user, revoked link/membership, disabled account, or invalid/expired signature receives a non-disclosing failure. A different claimant receives `409 INVITATION_ALREADY_USED`. Replaying a token never restores revoked access.

On MySQL `REPEATABLE-READ`, the same-claimant replay checks for active membership and employee link use locking current reads. This avoids evaluating a completed acceptance against a stale consistent-read snapshot.

## Implemented API boundary

Implemented routes are owner-scoped invitation list/create/status/resend/cancel, invitation registration and acceptance, current employee profile/link status, owner-authorized account-link revocation, and schedule/location/shift management (documented in the attendance API spec). Link history list/detail and attendance occurrence, clock, recap, photo, and correction routes remain design-only. The canonical OpenAPI contract lists registered routes; this document's broader attendance design is not an implemented API promise.

## Tenant resolution exception

The accept/register endpoints run before the invitee is a tenant member, so they cannot use the ordinary `ResolveTenantContext` membership middleware. Public registration has no tenant context and is scoped only by a valid invitation capability. Authenticated acceptance requires Sanctum and verified email, validates the capability first, and derives a one-operation tenant context from that exact invitation. It does not accept a client tenant ID as authority and cannot be used to call any general tenant endpoint. All other protected operations resolve `X-Tenant-ID` only through an active authenticated membership.

## Revocation and clock-in race

Membership revocation and account-link revocation atomically mark the membership revoked and close the link, retaining both rows/history. Employee endpoints and standard tenant selection exclude revoked memberships. User-account disablement blocks login and all bearer-token requests and revokes existing tokens; the membership/link remain for controlled account recovery.

Clock-in/out and revocation use a consistent lock order: employee, membership, link, then attendance occurrence. Recheck account status, membership status/role, link effective state, and employee lifecycle under lock immediately before committing the punch. If a punch commits first, it is valid as of that transaction and later requests fail after revocation. If revocation commits first, the punch fails. A staged selfie from a denied/revoked request is deleted; cleanup errors are surfaced and monitored.

An inactive/resigned employee cannot begin an occurrence or clock in. They may close an already-open attendance as a clock-out, subject to active user, membership, link, valid token, schedule/closure rules, and ordinary evidence validation. Historical record and own-photo reads remain available while all three access principals (user account, membership, employee link) are active.

## Flow diagram

```mermaid
sequenceDiagram
    participant O as Verified owner
    participant API as ORVANTA API
    participant DB as MySQL
    participant W as Invitation worker
    participant E as Employee email/client
    O->>API: Create invite (tenant + employee ID)
    API->>DB: Lock employee; enforce pending/quota/cooldown
    API->>DB: Insert invitation + outbox + audit (one transaction)
    W->>DB: Claim outbox; recheck current invitation/version/email
    W->>E: Send 72-hour signed capability
    E->>API: Invite-specific registration (new account only)
    API->>DB: Create unverified user + Phase 1 verify outbox; no membership
    E->>API: Phase 1 email verification, then login
    E->>API: Accept capability (verified authenticated account)
    API->>DB: Lock employee/invite/user/membership/link
    API->>DB: Consume invite + activate employee membership/link
    API-->>E: Employee self-service access
```
