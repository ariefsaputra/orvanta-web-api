# Phase 1: Tenant and Authentication

## Decisions

- A user may belong to multiple tenants.
- Public registration creates the account, its first tenant, and an `owner` membership in one database transaction.
- Public registration does not issue an access token. The account must verify email ownership before it can log in and obtain an operational token.
- Email verification uses a 60-minute signed URL and an explicit, CSRF-protected POST confirmation.
- Tenants use UUID primary keys.
- New tenant, membership, and personal access token tables explicitly use InnoDB; tenant-owned identifiers follow the shared-schema UUID convention.
- The existing `users.id` integer primary key and starter migrations remain unchanged.
- Tenant membership is stored in `tenant_memberships`; its composite primary key prevents duplicate memberships.
- Sanctum bearer tokens expire after 30 days. Only a token hash is stored; the plain-text token is returned once.

## Data model

```mermaid
erDiagram
    USERS ||--o{ TENANT_MEMBERSHIPS : joins
    TENANTS ||--o{ TENANT_MEMBERSHIPS : includes
    USERS ||--o{ PERSONAL_ACCESS_TOKENS : authenticates

    USERS {
        bigint id PK
        string name
        string email UK
        timestamp email_verified_at
        string password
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

    PERSONAL_ACCESS_TOKENS {
        bigint id PK
        morph tokenable
        string token
        timestamp expires_at
    }
```

`tenant_memberships` has foreign keys to both parent tables and cascades membership cleanup when either parent is deleted. Its `role` is assigned by the server; registration always creates the first membership as `owner`.

## Tenant resolution

Tenant-scoped API routes run Sanctum authentication before tenant resolution. Clients select an active tenant with `X-Tenant-ID`; the middleware looks up that tenant through the authenticated user's memberships and returns `404` when the user is not a member. The header is only a selection, never proof of access. The resolved tenant is held in a request-scoped `TenantContext`.

Every future tenant-owned query must use this context and enforce authorization policies. The membership check alone is not a substitute for resource-level authorization.

## Security controls

- Login is limited to five attempts per minute per IP/email key, ten attempts per minute per normalized email across IPs, and 30 attempts per minute per IP. The email limiter key is an HMAC, not the raw address.
- Registration uses a separate limiter (five attempts per minute per IP/email key and 30 per IP), so registration attempts cannot consume the login quota.
- Resend verification is rate-limited by an HMAC of normalized email (three per minute) and by IP (ten per minute); responses do not disclose account state.
- Tenant API routes require a verified user in addition to Sanctum authentication and tenant membership.
- Invalid login responses do not disclose whether an email address exists; unknown addresses use a dummy password-hash check to reduce timing differences.
- Registration returns the same generic `202 Accepted` response for new and existing email addresses. Duplicate registration does not create another tenant or resend verification.
- Passwords are hashed by Laravel's existing `hashed` cast and registration requires at least 12 characters.
- API resources omit passwords, access tokens, and the internal numeric user ID.
- The tenant list contains only memberships of the authenticated user and is paginated.

## Email verification lifecycle

New registrations create an unverified user, a first tenant, owner membership, and a pending email outbox event in one transaction. A bounded dispatcher atomically inserts a database queue job containing only the outbox UUID and transitions the event to `queued`. The worker loads the current user, creates a fresh signed URL, and sends the existing verification notification synchronously; it does not enqueue a nested mail job. Registration returns a generic `202 Accepted` body and never issues a token. Existing addresses return the same response and do not receive a message from registration; users request a resend separately.

The signed URL expires after 60 minutes. GET displays a confirmation form only, preventing common email security scanners from consuming the link. A CSRF-protected POST validates the signature, user ID, and hash of the current email, then updates `email_verified_at` only when it is still null. Reuse returns `409`; invalid hash/signature and expired links return `403`. Successful verification does not authenticate the user: they must log in to obtain a Sanctum token.

Login returns the same generic `401 Invalid credentials.` response for unknown, incorrect-password, and unverified accounts. Tenant endpoints enforce Laravel's `verified` middleware as well as Sanctum authentication; tenant membership checks are unchanged. The verification URL is not a bearer token and cannot authenticate against API routes.

The application still requires production mail transport, a supervised queue worker, scheduler, and shared database/cache configuration. The user, tenant, membership, and durable delivery intent commit together; the outbox retry and recovery flow handles delivery failures. The user may request a resend if delivery reaches a terminal failure.

## Not included in this phase

Tenant invitations and membership administration, role/permission management, password reset endpoints, and token refresh are not implemented. Token expiry currently requires the client to authenticate again.
