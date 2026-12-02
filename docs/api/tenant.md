# Tenant API

Phase 1 provides tenant membership listing and a membership-checked current-tenant lookup. It does not provide tenant creation, membership administration, role management, or a separate tenant-switch endpoint.

Both endpoints require `auth:sanctum` and verified email. For Flutter/mobile requests, send a Sanctum personal access token as a bearer token. No tenant context is required to list memberships. The context lookup requires `X-Tenant-ID`.

## List the authenticated user's tenants

- **Method:** `GET`
- **URL:** `/api/v1/tenants`
- **Description:** Paginated list of tenants connected to the authenticated user. Does not list other users' tenants.
- **Authentication:** Required; `Authorization: Bearer {{access_token}}`.
- **Tenant context:** Not required.
- **Required headers:** `Accept: application/json`.
- **Path parameters:** None.
- **Query parameters:** `page` (optional positive integer; Laravel paginator page, default 1). Page size is Laravel's default paginator size (15); no page-size override is implemented.
- **Request body:** None.
- **Validation:** Query pagination is handled by Laravel; there are no custom Form Request rules.
- **Success:** `200`, `data` array entries have `id` (UUID), `name` (string), and active membership `role`, plus Laravel `links` and `meta`.
- **Errors:** `401` unauthenticated/expired token; `403` unverified email; `500` unexpected server failure.
- **Rate limit:** No route-specific limiter is registered.

Response example:

```json
{
  "data": [
    {
      "id": "{{tenant_id}}",
      "name": "Example Company",
      "role": "owner"
    }
  ],
  "links": {
    "first": "{{base_url}}/api/v1/tenants?page=1",
    "last": "{{base_url}}/api/v1/tenants?page=1",
    "prev": null,
    "next": null
  },
  "meta": {
    "current_page": 1,
    "from": 1,
    "last_page": 1,
    "links": [
      {
        "url": null,
        "label": "&laquo; Previous",
        "active": false
      },
      {
        "url": "{{base_url}}/api/v1/tenants?page=1",
        "label": "1",
        "active": true
      },
      {
        "url": null,
        "label": "Next &raquo;",
        "active": false
      }
    ],
    "path": "{{base_url}}/api/v1/tenants",
    "per_page": 15,
    "to": 1,
    "total": 1
  }
}
```

The `role` field reflects the current active membership.

```bash
curl --request GET "{{base_url}}/api/v1/tenants" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer {{access_token}}"
```

**Related endpoint:** [Resolve a tenant for this request](#resolve-a-tenant-for-this-request).

## Resolve a tenant for this request

- **Method:** `GET`
- **URL:** `/api/v1/tenants/current`
- **Description:** Resolves the selected tenant after checking the authenticated user's membership. The result is request-scoped; it does not persist a preferred tenant or change server-side account state.
- **Authentication:** Required; verified user and Sanctum bearer token.
- **Tenant context:** Required through `X-Tenant-ID`.
- **Required headers:** `Accept: application/json`, `Authorization: Bearer {{access_token}}`, `X-Tenant-ID: {{tenant_id}}`.
- **Path/query parameters:** None.
- **Request body:** None.
- **Validation:** `X-Tenant-ID` must be a UUID. The tenant must be related to the authenticated user.
- **Success:** `200`, `data` contains the selected tenant `id`, `name`, and active membership `role`.
- **Errors:** `400` missing/malformed tenant header; `401` unauthenticated; `403` email not verified; `404` tenant is not a membership of the authenticated user; `500` unexpected server failure.
- **Rate limit:** No route-specific limiter is registered.

```json
{
  "data": {
    "id": "{{tenant_id}}",
    "name": "Example Company",
    "role": "owner"
  }
}
```

```bash
curl --request GET "{{base_url}}/api/v1/tenants/current" \
  --header "Accept: application/json" \
  --header "Authorization: Bearer {{access_token}}" \
  --header "X-Tenant-ID: {{tenant_id}}"
```

**Related endpoint:** [List the authenticated user's tenants](#list-the-authenticated-users-tenants).

## Tenant access flow

```mermaid
sequenceDiagram
    actor Client
    participant API as Tenant API
    participant Auth as Sanctum and verified middleware
    participant Membership as User memberships
    participant Context as Request-scoped TenantContext
    Client->>API: Request with bearer token
    API->>Auth: Authenticate and require verified email
    Auth-->>API: Authenticated user
    alt GET /tenants
        API->>Membership: Query only this user's tenant relations
        Membership-->>Client: Paginated tenant resources
    else GET /tenants/current
        Client->>API: Include X-Tenant-ID
        API->>Membership: Find selected tenant through user's memberships
        alt Member
            Membership->>Context: Set selected tenant for this request
            Context-->>Client: 200 selected tenant
        else Not a member
            API-->>Client: 404 Tenant not found
        end
    end
```

`X-Tenant-ID` is a selector, not authorization. Existing tenant-scoped business
endpoints also require this header and apply their own membership and resource
authorization; see the [mobile integration guide](README.md#mobile-integration-guide)
and [OpenAPI](openapi.yaml).
