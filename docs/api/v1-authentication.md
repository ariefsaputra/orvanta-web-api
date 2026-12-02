# API v1: Authentication

This document describes the authentication endpoints currently registered under `/api/v1`. The API returns JSON; send `Accept: application/json` on every request and `Content-Type: application/json` when sending a JSON body. The documented local server is `http://absensi.test`; replace it with the approved deployment origin.

## Endpoints

| Method | URL | Authentication | Tenant context | Success |
|---|---|---|---|---|
| `POST` | `/api/v1/auth/register` | Public | None | `202` |
| `POST` | `/api/v1/auth/login` | Public | None | `200` |
| `POST` | `/api/v1/auth/logout` | Sanctum personal access token | None | `204` |
| `GET`, `HEAD` | `/api/v1/auth/me` | Sanctum | None | `200` |
| `POST` | `/api/v1/auth/email/verification-notification` | Public | None | `202` |

Email verification itself is an HTML web flow outside the API prefix; see [Email verification](email-verification.md). Tenant endpoints are documented in [Tenant API](tenant.md).

## Registration

**Method:** `POST`  
**URL:** `/api/v1/auth/register`  
**Authentication:** Public.  
**Tenant context:** None; the first tenant and owner membership are created by the server.  
**Required headers:** JSON `Content-Type` for the request body; `Accept: application/json` recommended.  
**Path/query parameters:** None.  
**Request body:** The JSON object below.  
**Rate limit:** 5 requests/minute per IP/email pair and 30 requests/minute per IP.  

`POST /api/v1/auth/register` creates a new, unverified user, a first tenant, an `owner` membership, and a pending verification-email outbox event in one transaction. Duplicate addresses return the same response and do not create another tenant or resend an email.

### Request

All fields are required:

| Field | Type | Validation |
|---|---|---|
| `name` | string | Maximum 255 characters |
| `email` | string | Valid email, maximum 255 characters; trimmed and lowercased |
| `password` | string | At least 12 characters; must match `password_confirmation` |
| `password_confirmation` | string | Must exactly match `password` |
| `tenant_name` | string | Maximum 255 characters |
| `device_name` | string | Maximum 255 characters; accepted but not used to issue a token during registration |

The server does not accept a client-selected tenant ID. Extra request fields are not used to establish membership.

```json
{
  "name": "Ayu Pratama",
  "email": "{{email}}",
  "password": "{{password}}",
  "password_confirmation": "{{password}}",
  "tenant_name": "Example Company",
  "device_name": "Flutter Android"
}
```

### Success — `202 Accepted`

Identical for a new and an already-registered email:

```json
{
  "message": "If registration can be completed for this email, verification instructions will be sent."
}
```

No user, tenant, or token is returned. Registration only commits delivery intent; dispatch and delivery happen asynchronously.

### Errors

- `422`: invalid or missing request fields; Laravel JSON validation shape (`message`, `errors`).
- `429`: registration rate limit exceeded.
- `500`: unexpected server failure; details depend on deployment configuration and are not part of the stable API contract.

**Business rules:** Email addresses are normalized before lookup. A duplicate registration does not implicitly resend. No user/tenant details or token are returned. See [email verification](email-verification.md) to request a resend.  
**Related endpoint:** [Login](#login) after email confirmation.

### cURL

```bash
curl --request POST "{{base_url}}/api/v1/auth/register" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --data '{
    "name": "Ayu Pratama",
    "email": "{{email}}",
    "password": "{{password}}",
    "password_confirmation": "{{password}}",
    "tenant_name": "Example Company",
    "device_name": "Flutter Android"
  }'
```

## Login

**Method:** `POST`  
**URL:** `/api/v1/auth/login`  
**Authentication:** Public.  
**Tenant context:** None.  
**Required headers:** JSON `Content-Type` for the request body; `Accept: application/json` recommended.  
**Path/query parameters:** None.  
**Request body:** The JSON object below.  
**Rate limit:** 5 requests/minute per IP/email pair, 10/minute per normalized email across IPs, and 30/minute per IP.  

`POST /api/v1/auth/login` authenticates a verified user and returns a Sanctum personal access token. Email is trimmed and lowercased before lookup.

### Request

| Field | Type | Validation |
|---|---|---|
| `email` | string | Required, valid email, maximum 255 characters |
| `password` | string | Required |
| `device_name` | string | Required, maximum 255 characters; stored as the token name |

```json
{
  "email": "{{email}}",
  "password": "{{password}}",
  "device_name": "Flutter Android"
}
```

### Success — `200 OK`

```json
{
  "data": {
    "user": {
      "name": "Ayu Pratama",
      "email": "{{email}}"
    },
    "token": "{{access_token}}"
  }
}
```

The plain-text token is returned only at issuance. Store it in platform-secure storage; do not log it. Tokens expire after 30 days. Passwords and internal numeric user IDs are not included.

### Errors

- `401`: `{"message":"Invalid credentials."}` for unknown email, incorrect password, or an unverified account.
- `422`: invalid or missing request fields.
- `429`: login rate limit exceeded.
- `500`: unexpected server failure; details are not part of the stable contract.

The response intentionally does not distinguish an unverified account from invalid credentials. After verifying an email, the user must log in again to receive a token.

**Business rules:** Token lifetime is 30 days. Login does not require or accept a tenant context. See [current user](#current-authenticated-user) and [tenant API](tenant.md).  
**Related endpoints:** [Registration](#registration), [current user](#current-authenticated-user), [logout](#logout).

### cURL

```bash
curl --request POST "{{base_url}}/api/v1/auth/login" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --data '{
    "email": "{{email}}",
    "password": "{{password}}",
    "device_name": "Flutter Android"
  }'
```

## Current authenticated user

**Method:** `GET`  
**URL:** `/api/v1/auth/me`  
**Authentication:** Sanctum bearer token required.  
**Tenant context:** None.  
**Required headers:** `Authorization: Bearer {{access_token}}`; `Accept: application/json` recommended.  
**Path/query parameters:** None.  
**Request body:** None.  
**Validation:** None.  
**Rate limit:** No route-specific limiter is registered.  
`HEAD` is also accepted by Laravel for this GET route and returns headers without a response body.

`GET /api/v1/auth/me` returns the authenticated user's public profile. Email verification and tenant context are not required for this endpoint.

### Headers

| Header | Requirement |
|---|---|
| `Authorization` | `Bearer {{access_token}}` |
| `Accept` | `application/json` |

### Success — `200 OK`

```json
{
  "data": {
    "name": "Ayu Pratama",
    "email": "{{email}}"
  }
}
```

### Errors

- `401`: missing, invalid, revoked, or expired token.
- `500`: unexpected server failure; details are not part of the stable contract.

**Business rules:** Only the public user resource fields `name` and `email` are returned.  
**Related endpoints:** [Login](#login) and [logout](#logout).

### cURL

```bash
curl --request GET "{{base_url}}/api/v1/auth/me" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer {{access_token}}"
```

## Logout

**Method:** `POST`  
**URL:** `/api/v1/auth/logout`  
**Authentication:** Sanctum personal access token required.  
**Tenant context:** None.  
**Required headers:** `Authorization: Bearer {{access_token}}`; `Accept: application/json` recommended.  
**Path/query parameters:** None.  
**Request body:** None.  
**Validation:** None.  
**Rate limit:** No route-specific limiter is registered.  

`POST /api/v1/auth/logout` deletes only the current Sanctum personal access token. Other tokens belonging to the user remain valid. The endpoint requires a personal access token; a browser session alone is not sufficient for this controller action.

### Headers

| Header | Requirement |
|---|---|
| `Authorization` | `Bearer {{access_token}}` |
| `Accept` | `application/json` |

### Success — `204 No Content`

The response has no body.

### Errors

- `401`: missing/invalid authentication or no current personal access token.
- `500`: unexpected server failure; details are not part of the stable contract.

**Business rules:** Revokes only the supplied current token; clients should discard its local copy.  
**Related endpoint:** [Current authenticated user](#current-authenticated-user).

### cURL

```bash
curl --request POST "{{base_url}}/api/v1/auth/logout" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer {{access_token}}"
```

## Email verification notification (resend)

**Method:** `POST`  
**URL:** `/api/v1/auth/email/verification-notification`  
**Authentication:** Public.  
**Tenant context:** None.  
**Required headers:** JSON `Content-Type` for the body; optional `Idempotency-Key`.  
**Path/query parameters:** None.  
**Request body:** Required email object.  
**Rate limit:** 3 requests/minute per normalized email and 10/minute per IP.  

`POST /api/v1/auth/email/verification-notification` is public and does not require a bearer token. See [Email verification](email-verification.md) for request validation, idempotency, privacy behavior, and delivery flow.

### Quick contract

- Required JSON body: `{"email":"{{email}}"}`; email is trimmed/lowercased, valid, and at most 255 characters.
- Optional `Idempotency-Key`: 1–255 printable ASCII characters excluding spaces and controls.
- Success: generic `202 Accepted` response, identical for unknown, verified, or unverified addresses.
- `422`: validation failure; `429`: rate limit; `500`: unexpected server failure.
- An outbox event is added only when the address belongs to an existing, unverified account.

**Related endpoints:** [Registration](#registration) and the [browser verification routes](email-verification.md#endpoints).

### cURL

```bash
curl --request POST "{{base_url}}/api/v1/auth/email/verification-notification" \
  --header "Accept: application/json" \
  --header "Content-Type: application/json" \
  --header "Idempotency-Key: {{resend_request_id}}" \
  --data '{"email":"{{email}}"}'
```

Omit the `Idempotency-Key` header when the client has no stable request identifier. Reusing the same key for the same account and endpoint reuses its delivery event while its idempotency record is retained; omission creates a fresh event per request.

## Authentication flows

### Registration

```mermaid
sequenceDiagram
    actor Client
    participant API as Registration API
    participant DB as Database transaction
    participant Outbox as Email outbox
    participant Worker as Dispatcher and worker
    participant Mail as Mail provider
    Client->>API: POST /api/v1/auth/register
    API->>DB: Create unverified user, tenant, owner membership
    API->>Outbox: Create pending verification event
    DB-->>API: Commit atomically
    API-->>Client: 202 generic response; no token
    Worker->>Outbox: Dispatch event and load current user
    Worker->>Mail: Send verification email
```

### Login

```mermaid
sequenceDiagram
    actor Client
    participant API as Login API
    participant Auth as Authentication service
    participant DB as User and token store
    Client->>API: POST /api/v1/auth/login
    API->>Auth: Validate credentials
    Auth->>DB: Find user and check password
    Auth->>Auth: Require verified email
    Auth->>DB: Issue Sanctum personal access token
    API-->>Client: 200 user profile and plain-text token
```

## Flutter client reference

- Configure the API origin per build environment. The repository documents `http://absensi.test` for local development; production origin is deployment-specific.
- Send JSON requests with `Accept: application/json` and `Content-Type: application/json`.
- Registration is not an authenticated state. Show a neutral “check your email” state after `202`; do not expect a token.
- Open the emailed verification link in a browser/system web view. The current verification flow is an HTML signed-link GET followed by a CSRF-protected POST form; there is no mobile JSON confirmation endpoint.
- After successful verification, submit login and securely store `data.token`. Send it as `Authorization: Bearer <token>` on protected calls. Do not log, include in URLs, or persist in ordinary preferences.
- A `401` during login intentionally gives no account-state detail. `401` on protected requests means the client should authenticate again. Tokens expire after 30 days; there is no refresh endpoint.
- A `403` on tenant routes can indicate an unverified user. Tenant list/current endpoints also require an authenticated, verified account.
- Select a tenant per request using `X-Tenant-ID` on `GET /api/v1/tenants/current` and other tenant-scoped business endpoints; the server checks membership and resource authorization. `GET /api/v1/tenants` does not require the header. There is no separate tenant-switch endpoint or server-side current-tenant preference.
- On logout, clear the local token after `204`. The API revokes only the token used for the request.
- Parse validation responses from `message` and `errors`; handle `429` without tight retry loops and honor `Retry-After` when present.

For machine-readable schemas and every route, see [OpenAPI](openapi.yaml). Error and throttling details are in [Error handling](error-handling.md) and [Rate limiting](rate-limiting.md).
