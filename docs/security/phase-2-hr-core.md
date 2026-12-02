# Phase 2 HR Core Security and Authorization

## Authorization boundary

Every Phase 2 endpoint requires all of:

1. Sanctum bearer authentication.
2. Verified email.
3. Valid `X-Tenant-ID` resolved through the authenticated user's `tenant_memberships`.
4. `owner` membership in the resolved tenant.

No client body or query parameter chooses `tenant_id`. The existing membership role is the only authorization source. `member` access is denied for all HR Core routes until an explicit permission model is approved. No admin bypass or cross-tenant super-admin path exists.

## Tenant and relationship integrity

- Scope all reads and writes by the current request's `TenantContext`.
- Use composite tenant-aware foreign keys for employee, organization, manager, and document relationships.
- Return `404` when a resource ID is outside the current tenant, rather than disclosing whether it exists elsewhere.
- Validate active state and relationships on the server. Validate manager self-reference and reporting cycles before writes.
- Do not infer identity or account authorization from employee email. Employee records are separate from login users.
- Change-event and contract/assignment history is not user-editable or hard-deleted by API operations.

## Personal data and files

- Return only API Resource allowlisted fields.
- Never return stored filesystem paths, credentials, token values, or document contents in metadata responses.
- Validate file size, detected MIME/content, and allowed extension. Use random server-generated storage names; never trust a client path or filename as a storage path.
- Store documents, profile photos, and company logos on the private local disk, not `public` storage and not through `storage:link`.
- Download routes repeat authentication, verification, tenant, owner, employee, and document checks before reading bytes.
- Do not expose public or permanent file URLs. No signed-download URL endpoint is provided.
- Document archive and employee archive do not destroy file bytes. Data retention and erasure policy requires separate approval.

## Import safety

- Restrict CSV to 5 MiB and 500 rows; require exact headers and validate every row before writing.
- Reject duplicate keys and cross-tenant/inactive relationships before any writes.
- Commit a valid import in one transaction; invalid rows commit nothing.
- Never execute formulas or evaluate spreadsheet content. Do not retain source CSV.
- Import errors include line numbers and validation reasons, not raw row dumps, secrets, or uploaded file content.

## Abuse and operations

Phase 2 routes have IP-keyed rate limits (120 requests/minute); upload/import routes additionally allow 10/minute. Their throttle middleware runs after authentication, email verification, tenant resolution, and owner authorization, but limiter buckets are intentionally keyed by source IP rather than user or tenant. `TRUSTED_PROXIES` is empty by default, so forwarded client-IP headers are ignored. When deployed behind a proxy, configure only its explicit IP/CIDR allowlist and ensure it overwrites forwarding headers; wildcard entries are rejected. Multi-instance enforcement requires a shared cache store. Operators must restrict private storage, database access, and backups; application-level authorization is required even if storage is private.

## Residual production gates

Validate private-disk permissions, backup encryption/retention, upload scanning requirements, reverse-proxy/body-size limits, cache sharing, MySQL composite-FK behavior, and HR-data retention with deployment owners. Local tests do not establish production storage isolation.
