# System endpoint

## Application health check

- **Endpoint name:** Laravel health check
- **Method:** `GET`
- **URL:** `/up`
- **Description:** Registered by Laravel through the application bootstrap health URI. Dispatches Laravel's health-diagnosis event and reports whether the application request completed.
- **Authentication:** Public; no bearer token
- **Tenant context:** Not applicable
- **Required header for JSON:** `Accept: application/json`. Without a JSON Accept header, the route returns an HTML health page.
- **Path/query parameters:** None
- **Request body:** None
- **Validation:** None
- **Success:** `200`; JSON clients receive `{"status":"up"}`. HTML clients receive the framework health page.
- **Errors:** `500` if a health-diagnosis listener fails. With debug mode disabled, JSON clients receive `{"status":"down"}`; with debug enabled, framework exception behavior applies.
- **Rate limit:** No route-specific limiter is registered.

```bash
curl --request GET "{{base_url}}/up" \
  --header "Accept: application/json"
```

```json
{
  "status": "up"
}
```

This is a process/application health response, not a detailed dependency-readiness report. The current repository does not register additional health-diagnosis checks.

**Related endpoints:** None. This health route is not part of the versioned `/api/v1` business API.
