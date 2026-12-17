# Phase 3 — Attendance Security and Anti-Fraud Design

Status: partial implementation. Employee invitation/account-linking, schedule-management, and Attendance Engine controls described as implemented below are present in code. Disposable MySQL/full-regression evidence and production deployment controls require separate verification. No face recognition, liveness provider, or device attestation is implemented.

## Authentication and tenant isolation

- Require Sanctum bearer authentication, verified email, and active user account, then resolve `X-Tenant-ID` through the authenticated user's active `tenant_memberships`. A header is a selector, not proof of access. Invitation acceptance is the only tenant-resolution exception: after validating the signed invitation, derive a single-operation tenant scope from its persisted invitation row; do not require or trust a client tenant header and do not expose general tenant access.
- Management routes (policy, locations, shift/schedule definitions, assignments, tenant recaps) remain `owner`-only, consistent with Phase 2 HR Core.
- Employee self-service requires a verified active account, active `employee` membership, and active explicit employee-user link in the selected tenant. `employee` grants only self-service and no HR Core access. Resolve employee identity on the server; ignore/reject client-supplied employee IDs. An `owner` cannot use employee-self-service routes even if linked to an employee. Active employment is required for new clock-in; an inactive employee may clock out only an already-open record and may read own history/photos while account, membership, and link remain active.
- Do not allow HR/admin clock-in or clock-out on behalf of an employee in the standard MVP flow. Owner routes remain configuration/reporting only.
- Query every attendance, event, photo, adjustment, schedule, and location through current tenant context. Return `404` for another tenant's resource. Composite `(tenant_id, id)` foreign keys must reject cross-tenant database relationships.
- Employee status is distinct from account/token status. Deactivation, resignation, or archive blocks new attendance and invitation acceptance but does not silently delete a user or revoke their token; only an existing open record may be clocked out. Membership revocation, link revocation, or user-account disablement blocks employee self-service and history access immediately. Disabling an account must reject authentication/use of existing tokens; the additive account-status implementation must enforce this centrally. No lifecycle action deletes attendance history.

## Invitation and account-link security

- Owner invitation targets only the current email on a same-tenant HR Core employee record; the client cannot submit a replacement email or tenant ID. Email is a delivery destination, never proof of identity.
- Create invitation and delivery-outbox intent in one transaction. Phase 1 `email_outbox` is user-bound and verification-only; do not attribute invitation delivery to the owner. The dedicated invitation outbox contains only invitation ID/version and sanitized operational metadata.
- Store a keyed HMAC of the normalized employee email for invitation matching, with key versioning. Do not copy raw recipient email into invitation/outbox payloads. The HR Core employee remains the address source; if it changes before send/acceptance, cancel/deny the invitation and require a new one.
- Generate a signed invitation capability per delivery intent. Bind purpose, invitation ID, tenant ID, token version, UTC expiry, and signing-key version; validate current pending state, active employee, and current email digest again at acceptance. Keep versioned digest and signing-key rings separate; retain old versions while referenced by a live invitation, dedupe reference, outbox job/lease/retry, or related processing. Do not store raw capability/signature or URL, emit it in logs/analytics, or expose it in owner invitation status.
- The configured invitation link base URL must be a valid HTTPS URL outside local/testing environments; reject credentials, query strings, and fragments. The worker constructs the signed link from configuration and current persisted invitation state.
- Use TLS, generic public registration responses, bounded rate limits by source IP and invitation/tenant where possible, and uniform account-existence behavior. Invite-specific registration derives email from invitation and creates an unverified user only; it creates no membership/link and cannot create an owner tenant.
- Invitation lifetime is 72 hours from each committed delivery intent. Permit at most 3 resend/reinvite intents per tenant+employee in a rolling 24-hour window and enforce a 60-second cooldown between all delivery intents, including the initial send. Serialize these rules by locking the tenant-scoped employee row before checking/writing quota and delivery audit state. Count committed intent independent of provider success; cancellation, IP changes, owner changes, and new invitation IDs cannot reset quota. Return `429` and `Retry-After` for cooldown/quota failures. Cache/IP throttles are supplemental only.
- Existing accounts must authenticate and have a verified email equal to the normalized invitation destination. The acceptance transaction locks employee, invitation, user, membership, and link rows; it atomically consumes the invitation and creates/activates exactly one `employee` membership and link. A retry from the same claimant is idempotent only while the link and membership are active; a different claimant gets a non-disclosing conflict. Expired, cancelled, email-mismatched, inactive-employee, and cross-tenant attempts create no partial access.
- Resend rotates token version, signing version/capability, and expiry and supersedes pending old-version delivery intents. Expired invitations are terminal; a new invitation is a reinvite subject to the same quota/cooldown. Cancellation invalidates all links immediately. The worker rechecks pending state, version, expiry, employee active state, and current email digest immediately before sending. Delivery is at-least-once; duplicate messages are acceptable, duplicate acceptance is not.
- Prevent account-link hijacking with one active link per employee and one active employee link per user/tenant. Never infer identity from employee email, permit user-selected employee IDs, or auto-link after a login-email change. Owner membership must not be downgraded by employee invitation.
- Membership revocation or link closure blocks subsequent operations immediately; the tenant resolver must exclude revoked membership rows. Keep the row for history/FK integrity and set its status revoked. Logout/token revocation blocks the token. User disablement blocks all protected access and must invalidate/reject existing tokens. Neither action deletes attendance/history. Employee deactivation, resignation, or archive blocks new clock-in and invitation acceptance; an existing open record may be clocked out and own historical self-read remains available while account, membership, and link remain active.

## Concurrency and failure controls

### Implemented schedule-management controls

- Location timezone, shift, schedule, and employee schedule-assignment endpoints use the existing authenticated, verified, selected-tenant owner middleware and HR Core rate limiter. Employee-role users cannot manage these resources.
- Request bodies prohibit `tenant_id`; tenant scope comes from `TenantContext`. Resource reads and mutations query by the selected tenant, and composite foreign keys bind location settings, shifts, schedule days, assignments, employee, schedule, and actor membership.
- Timezone identifiers are checked server-side against the IANA identifier list. Shift type fields are mutually exclusive; time ranges, break order/overlap/duration, exactly seven distinct ISO weekdays, same-tenant active shifts, active employee, and work-location timezone are validated before writes.
- Assignment creation locks the tenant-scoped employee row inside a transaction before reading assignment history. Replacing an open interval closes it at the prior day; other overlapping effective ranges fail validation. No existing assignment row is deleted.
- Schedule resolution derives employee identity from the authenticated user plus active selected-tenant employee membership/link. It rejects inactive employees, absent/ambiguous effective HR assignments, invalid/missing location timezone, absent/ambiguous schedule assignments, inactive schedule, nonworking day, and inactive/missing shift. It does not accept a client-selected employee, shift, work date, or occurrence and does not create an occurrence.
- MySQL row-lock behavior and schema constraints require the dedicated guarded disposable MySQL integration tests. SQLite feature tests alone do not prove concurrency serialization or foreign-key behavior under MySQL.

- Invitation creation/resend/reinvite, acceptance, and cancellation lock rows in a consistent order beginning with the tenant-scoped employee, then invitation, membership, and account-link rows. Enforce one pending invitation per employee and unique active membership/link constraints in MySQL as a second line of defense.
- Cooldown/quota checks read delivery events with locking current reads after the employee lock, avoiding a stale `REPEATABLE READ` snapshot when concurrent resend requests serialize.
- Concurrent accepts serialize; only the winner consumes the invitation and creates membership/link. Resend-first rotates the capability so the old acceptance fails; accept-first makes resend conflict. Two employees cannot link to one user in the same tenant, and one employee cannot have two active linked users.
- Clock-in/out rechecks user account status, membership status, link status, and employee eligibility inside the same transaction that locks the attendance occurrence. Revocation and clock command serialize on the same relevant employee/membership/link rows. If revocation wins, punch is denied; if a valid clock-out wins first, it commits before revocation. A revoked user cannot clock out after revocation.
- Acceptance never creates a membership before email verification and capability checks. A stale/outbox duplicate can send only a capability that still passes current state/version/expiry/digest validation; provider delivery already accepted cannot be retracted, but cancellation makes the capability inert.
- Digest keys and signature keys are independent versioned secrets. Rotation records a key version in each invitation/outbox reference; remove a retired key only after no retained invitation, dedupe, retry, lease, or outbox payload can require validation or processing with it.

## GPS and location fraud

### Implemented controls

- Validate numeric latitude/longitude ranges, finite accuracy, capture-age bounds, and work-date schedule eligibility.
- Compute distance server-side against the scheduled location's persisted center/radius snapshot; never accept a client distance or `inside_geofence` assertion.
- Require the location to be active, assigned to the employee on the occurrence date, and configured with timezone and geofence data.
- Rate-limit punches and log sanitized rejection codes; use server UTC receipt time.
- Persist accepted coordinates, reported accuracy, server-computed distance, and validation outcome only as permitted by the approved privacy policy.
- An outside-radius self-service punch requires a nonblank reason, recorded with the outside result in its immutable event; it does not bypass other eligibility, GPS, or selfie checks.

### Risk signals, not proof

- GPS spoofing, rooted/jailbroken devices, emulator use, mock-location flags, client clock changes, and modified Flutter binaries cannot be conclusively detected by a generic server API.
- Android Play Integrity / iOS App Attest, if later approved, can raise abuse cost but do not prove physical presence or prevent all replay.
- The client-reported `is_mock_location` or device/app version is untrusted metadata. It must not be treated as a security decision or identity credential.
- Server-side geofence validation proves only that the submitted coordinates fall in the boundary; it does not prove that the device captured them honestly.
- Reject stale/poor-accuracy location rather than claiming that a numeric accuracy radius eliminates spoofing.

## Selfie and private storage

- Require a selfie for both clock-in and clock-out. Accepted formats are JPEG, PNG, WebP; each file is limited by tenant policy and hard-capped at 5 MiB.
- Validate server-detected MIME/content, image decoding, dimensions, and size; do not trust filename, extension, or client MIME. Re-encode through GD to remove metadata and use a random storage name.
- Store on the non-public `hr-private` disk in the `attendance/` namespace. Never create a public symlink.
- Persist private object path, detected MIME, byte size, sanitized-image checksum, dimensions, and upload time. API resources expose only a protected download route, never paths or permanent public URLs.
- Download requires owner or active subject-link authorization, tenant/record/event relationship validation, and no-store/nosniff/restrictive content policy headers. Successful downloads create immutable `attendance_photo_access_events` rows. No signed public URLs.
- A file write and SQL transaction are not atomic. On the approved single local host, hold the persistent attendance OS lock, commit a tenant-owned cleanup intent before writing, and reconcile under the same lock only after locking the intent row and checking committed photo metadata. Failed cleanup remains observable and retryable; never use age alone as proof that a writer has stopped. Sanitized image preparation is memory-only.
- Do not retain a rejected selfie. Retain sanitized failure outcome and correlation data only if the approved privacy and abuse-monitoring policy permits it.
- Face recognition and liveness are not present and must not be claimed. Any later provider requires a separate legal/privacy/security assessment, consent model, retention rules, and contract.

## Idempotency, state, and replay

- Require a bounded opaque `Idempotency-Key` for clock-in/out. Bind the key to resolved tenant, employee, command, and canonical request fingerprint, including image digest.
- Exact retry returns the prior response/result; same key with changed request or command returns `409 IDEMPOTENCY_KEY_REUSED`.
- Treat the attendance record as the occurrence identity. Lock the tenant-scoped employee before resolving/materializing the occurrence, then lock the one `(tenant_id, employee_id, work_date)` row. The database unique key prevents duplicate occurrence rows under overlapping scheduler/clock-in requests; a losing insert reloads and validates the winner.
- Clock-in never accepts an employee or occurrence ID. Resolve the effective assignment, schedule assignment, location timezone, and shift server-side. Clock-out finds the linked employee's one open occurrence, including an overnight occurrence from the prior local work date; it cannot switch to another occurrence.
- Enforce at most one clock-in and one clock-out event per occurrence with locked state transitions and a nullable unique punch slot on the event (`clock_in`/`clock_out`; non-punch events use `NULL`). InnoDB unique indexes permit multiple `NULL` values, so correction/system events remain repeatable. Idempotency keys protect exact request retries; state and punch-slot uniqueness protect retries with new keys or concurrent requests.
- Enforce `scheduled → clocked_in → completed`; terminal system states reject further clock commands. Require a clock-in selfie/location and a clock-out selfie/location.
- Do not let a client send official `clocked_at`, shift, location ID, work duration, late/early flags, or geofence result.
- Do not accept offline punch times. Retries reuse their original result; stale deferred events go through correction requests.
- Derive the local `work_date` from the shift start in the effective work location's IANA timezone; store official punch instants in UTC. Overnight elapsed time and break overlap are calculated once on that same record, independent of the clock-out calendar date. A correction request references the existing occurrence and never creates or rekeys one.

## Device and token security

- Sanctum bearer tokens are secrets. Store in platform secure storage (Android Keystore-backed / iOS Keychain), never logs, analytics, URL, or unencrypted preferences; use HTTPS only.
- An optional installation identifier is a correlation/risk signal, not a trusted device identity. Avoid raw persistent hardware IDs; store a keyed HMAC if device correlation is approved and rotate/manage its key.
- Use current Phase 1 token expiry and logout behavior. A later device-management/revocation requirement needs an explicit policy. Membership/link revocation gates authorization even if a bearer token remains valid; employee status does not automatically revoke unrelated tenant tokens.
- Mobile requests must not embed privileged owner credentials. Owner functions are for authorized operators using their own verified account.

## Rate limiting and abuse monitoring

Proposed limits (tune with pilot and shared-cache capacity):

- Self-service history/status: 60 requests/minute per authenticated employee and source IP.
- Clock commands: 6 attempts/minute per employee and 20/minute per source IP.
- Selfie uploads: 5/minute per employee and 10/minute per source IP, with PHP/reverse-proxy body-size limits at or below approved application limits.
- Configuration and recap routes: 120/minute per source IP, following current HR API limit.
- Use shared cache across application nodes. Source IP correctness depends on explicit `TRUSTED_PROXIES`; never wildcard-trust forwarded headers.

Monitor repeated outside-geofence/poor-accuracy/stale-capture failures, idempotency conflicts, many accounts/devices per source, storage failures, scheduler lag, unmatched employee links, and private photo read denials. Logs must not contain tokens, image content, raw device identifiers, or unnecessary GPS coordinates.

## Privacy and retention

Precise location, selfie images, time records, employee identity, invitation status, and attendance corrections are sensitive employment data. Apply data minimization, owner/self role restrictions, audit invitation operations and photo downloads, encryption in transit and at rest where available, private backups, and access-limited operations.

The product has not approved a retention period, legal basis/consent language, deletion/subject-access workflow, or hold policy. Do not silently auto-delete attendance or selfie evidence. Obtain privacy/legal approval before production; consider separate shorter selfie retention from attendance metadata only after an approved policy and audit-safe design exist.

## Residual limitations

GPS validation cannot guarantee physical presence or prevent rooted-device/spoofed-GPS attacks, and a selfie does not prove liveness or identity. The code does not establish production storage ACLs, malware scanning, backup encryption, or proxy topology. Multi-host and network-filesystem selfie storage are unsupported and require a separately approved architecture; the single-host guard requires deployment enforcement. These controls and the privacy/retention policy require deployment validation.
