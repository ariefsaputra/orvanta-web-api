# Rate limiting

Rate limits are defined by named Laravel limiters and keyed by the request IP and/or normalized email. All windows below are one minute. Requests that exceed a limit return HTTP `429 Too Many Requests`. Exact `Retry-After` timing depends on the active limiter bucket; clients should honor `Retry-After` when present and avoid aggressive retries.

| Route | Per normalized email | Per IP | Combined behavior |
|---|---:|---:|---|
| `POST /api/v1/auth/register` | 5/minute for the IP/email pair | 30/minute | Registration uses a limiter independent from login |
| `POST /api/v1/auth/login` | 10/minute across IPs; also 5/minute per IP/email pair | 30/minute | All three applicable buckets must allow the request |
| `POST /api/v1/auth/email/verification-notification` | 3/minute | 10/minute | Both buckets apply |
| `GET /email/verify/{id}/{hash}` | — | 10/minute | Shared IP bucket with the POST confirmation route |
| `POST /email/verify/{id}/{hash}` | — | 10/minute | Shared IP bucket with the GET confirmation route |
| HR Core API routes | — | 120/minute | Applied after authentication, email verification, tenant resolution, and owner authorization |
| HR Core file/import routes | — | 10/minute | Additional limit alongside the 120/minute HR Core route limit |
| Employee self-service, attendance clocking/photos, and invitations | See [attendance rate limits](v1-attendance.md#implemented-rate-limits) | See [attendance rate limits](v1-attendance.md#implemented-rate-limits) | Multiple user, tenant, and IP limits can apply |
| Other protected API routes | Endpoint-specific | Endpoint-specific | Consult route middleware and OpenAPI; infrastructure-level limits are deployment-specific |

## Privacy and keying

- Login and resend limiter keys for email use an HMAC of the normalized email, rather than a raw email address.
- Registration uses a separate IP/email key from login, so registration requests do not consume the login email quota.
- IP-based buckets use the direct peer address by default; forwarded headers are ignored unless `TRUSTED_PROXIES` explicitly lists the proxy IP/CIDR. Wildcards are rejected. Incorrect allowlists or proxies that preserve client-supplied forwarding headers may cause clients to share a bucket or spoof their apparent address.
- Multi-instance deployments need a shared cache store for consistent throttling. Local per-instance cache can make aggregate limits inconsistent.
- HR Core limiters are intentionally IP-keyed even though their middleware runs after authentication, email verification, tenant resolution, and owner authorization; user and tenant identity do not define those buckets.
- Rate-limit values are enforced server-side and are not configurable through the API.

## Client behavior

- Treat `429` as temporary; do not immediately retry in a tight loop.
- Respect `Retry-After` when present. If absent, use bounded client-side backoff.
- A `429` on resend should not cause the client to disclose whether an address exists.
- A verification browser link is rate-limited by source IP, not by user or email.

Rate-limit settings should be revalidated against deployed shared-cache and trusted-proxy configuration; production readiness remains an external deployment gate.
