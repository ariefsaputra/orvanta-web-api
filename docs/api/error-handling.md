# Error handling

Use the HTTP status code as the primary signal, then parse the response body when it is JSON. API examples assume `Accept: application/json`. HTML verification routes are browser interactions and should not be treated as JSON APIs.

| Status | Meaning in the current Phase 1 API | Client action |
|---:|---|---|
| `200` | Login, current-user, tenant-list, or current-tenant success; verification HTML success uses `200` | Parse according to endpoint content type |
| `202` | Registration or resend accepted for processing; does not mean authenticated or delivered | Show neutral email instructions; do not enter authenticated state |
| `204` | Current bearer token revoked by logout | Clear the local token; no response body |
| `400` | Missing or malformed `X-Tenant-ID` on current-tenant lookup | Correct the tenant header |
| `401` | Missing/expired/revoked token, or generic login credential failure | Reauthenticate; do not infer whether an account exists |
| `403` | Tenant access blocked for unverified account, or invalid/expired signed verification URL | Complete verification or request a new email link; never retry the same invalid link |
| `404` | Tenant ID is not in the current user's memberships; route/resource not found | Do not infer whether another user's tenant exists |
| `409` | The signed verification URL was already successfully used | Treat as already verified; sign in |
| `419` | Browser CSRF/session token failure during verification POST | Reload the signed URL in a browser and submit its form |
| `422` | Form Request validation failed | Correct fields identified under `errors` |
| `429` | Route rate limit exceeded | Wait; honor `Retry-After` if present |
| `500` | Unexpected server failure | Show a generic failure; use a request/correlation ID if supplied by deployment, and do not retry sensitive operations blindly |

## JSON validation format

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "field": [
      "A validation message."
    ]
  }
}
```

`errors` is a mapping from field names to arrays of messages. Message text may vary with Laravel's installed locale and validation rule. Do not write client logic based on exact prose.

## Endpoint-specific authentication errors

- Login's `401` body is `{"message":"Invalid credentials."}` for unknown users, wrong passwords, and unverified users.
- Other protected API `401` responses are Laravel authentication failures.
- Tenant endpoints require verified email and return `403` for an unverified account.
- Logout requires an actual Sanctum personal access token; it revokes only the current token.
- A verification URL is not an API bearer token.

## Operational cautions

- A `202` registration response does not prove that the email was delivered or that a user was newly created.
- A `202` resend response intentionally does not reveal whether the address exists or is verified.
- The signed-link browser flow may return HTML rather than JSON, including for errors.
- Detailed `500` messages are not contracted and must not be exposed in production.
