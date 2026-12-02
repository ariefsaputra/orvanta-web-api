# Phase 2 Employee Data Dictionary

All records are tenant-scoped. UUIDs and `tenant_id` are internal identifiers;
API resources omit `tenant_id`, filesystem paths, and raw account tokens.

| Entity/field | Type | Required | Notes / sensitivity |
|---|---|---:|---|
| Company profile `company_name` | string | Yes | Public-facing display name stored on the existing tenant |
| Company profile `company_code` | string | No | Tenant-scoped identifier |
| `legal_name`, `address`, `industry`, `business_type` | strings | No | Company/legal details |
| `email`, `phone` | strings | No | Company contact data |
| `company_status` | enum | Yes | `active`, `inactive` |
| `timezone` | IANA timezone | Yes | Defaults to `UTC` |
| Department `code`, `name` | strings | Yes | Code is uppercase and unique per tenant |
| Department `parent_id` | UUID | No | Same-tenant active department; cycles are rejected |
| Position `code`, `name` | strings | Yes | Code is uppercase and unique per tenant |
| Position `department_id` | UUID | No | Same-tenant active department |
| Work location `code`, `name` | strings | Yes | Code is uppercase and unique per tenant |
| `latitude`, `longitude` | decimal | No | Supplied together; latitude −90..90, longitude −180..180 |
| `geofence_radius_meters` | integer | No | 1..100,000 metres; no attendance validation is performed |
| Employee `employee_number`, `first_name`, `join_date` | string/date | Yes | Employee number uppercase, tenant-unique |
| `last_name`, `display_name`, `email`, `phone`, `birth_date`, `gender`, `address` | values | No | Personal data; owner-only API access |
| `status` | enum | Yes | `active`, `inactive`, `suspended`, `resigned`, `terminated` |
| `profile_photo_path` | private path | No | Never included in API responses |
| Assignment department/position/location/manager IDs | UUIDs | No | Same-tenant; effective-dated history |
| Assignment `effective_from`, `effective_to` | dates | Yes/No | Non-overlapping ranges; changes append history |
| Contract number/type/start/end/status/notes | values | See API | Tenant-unique number; no compensation or payroll fields |
| Document type/title/original filename/MIME/size | values | Yes | Metadata; document bytes remain private |
| Document `storage_path` | private path | Yes | Never included in API responses or downloadable URLs |
| Change event actor/type/changed fields/context | values | Yes | No old/new personal-data values are retained |

Employee documents, birth dates, addresses, contact data, manager relationships,
and private file bytes are sensitive HR data. Access is tenant-owner-only until
an explicit HR permission model is approved. Employee records are separate from
login accounts; lifecycle changes do not revoke user tokens or delete accounts.
Future API versions may narrow data exposure after a field-level permission and
privacy-retention policy is approved.
