# Common response formats

Most `/api/v1` operations return JSON when `Accept: application/json` is sent.
Private photo, document, and PDF download endpoints return binary content on
success; consult the endpoint's OpenAPI response. Web email verification routes
return HTML pages on success. A route may return framework-generated error
bodies, so clients should rely on status codes and documented fields rather
than undocumented text.

## Generic accepted response

Registration and resend return `202 Accepted` with the same message:

```json
{
  "message": "If registration can be completed for this email, verification instructions will be sent."
}
```

No token or account state is included.

## User resource

Authentication responses expose only:

```json
{
  "name": "Ayu Pratama",
  "email": "{{email}}"
}
```

The `GET /auth/me` response wraps this in `data`. Login wraps it as `data.user` and also returns `data.token`. Password, token hash, internal numeric user ID, and other model fields are not exposed by the resource.

## Tenant resource

```json
{
  "id": "{{tenant_id}}",
  "name": "Example Company"
}
```

The tenant membership list is a Laravel paginated resource response with `data`, `links`, and `meta`. The current-tenant endpoint returns the selected resource under `data`. Membership role is not returned.

## Validation errors

Laravel JSON validation failures use HTTP `422` and this shape:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "email": [
      "The email field must be a valid email address."
    ]
  }
}
```

The message text varies by failed rule and locale. Error keys identify invalid input fields. Do not assume one error message per field.

## Authentication and authorization errors

Examples of stable endpoint-specific messages:

```json
{
  "message": "Invalid credentials."
}
```

Login uses this same `401` response for unknown, wrong-password, and unverified accounts.

```json
{
  "message": "Unauthenticated."
}
```

Protected API routes return `401` when no acceptable authentication is supplied. Tenant API routes return `403` for an authenticated but unverified account.

## No-content response

`POST /api/v1/auth/logout` returns `204 No Content`; clients must not expect a JSON body.

## Rate-limit response

Laravel returns `429 Too Many Requests`, normally with a JSON `message` for an API request. `Retry-After` and rate-limit headers may be present. See [Rate limiting](rate-limiting.md).

## Not found and internal errors

- An unowned tenant selected by `X-Tenant-ID` returns `404` with `{"message":"Tenant not found."}` to avoid disclosing tenant existence.
- Unmatched routes use Laravel's framework error response; exact body text is not part of the endpoint contract.
- `500` is reserved for unexpected server errors. With production debug disabled, detailed exception information must not be exposed; clients should not depend on a particular body.

## Web verification responses

The two `/email/verify/...` routes return HTML pages on success. Invalid/expired signed URLs and mismatched email hashes return `403`; reuse after successful confirmation returns `409`. A CSRF/session failure is a web response (Laravel `419`), not a JSON API validation response.
