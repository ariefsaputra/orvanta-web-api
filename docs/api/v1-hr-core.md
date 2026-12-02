# API v1 — HR Core

All paths use the `/api/v1` prefix and JSON unless identified as a file transfer.
Each operation requires a Sanctum bearer token, verified email, and
`X-Tenant-ID` for an active membership in the selected tenant. Operations
require an owner, except employee list and creation, employee detail, photo
download and assignment history, company profile reads, department and position lists, and individual department, position and
work-location reads. These operations also permit HR. HR creation does not
permit assignment fields. Other roles receive `403`;
resources outside the selected tenant are indistinguishable from missing
resources (`404`). The tenant ID is never accepted from a request body.
Reading company profile creates an empty profile if one does not yet exist.

## Endpoints

| Method | Path | Purpose |
|---|---|---|
| `GET`, `PUT` | `/company-profile` | Read/update profile; `company_name` synchronizes `tenants.name` |
| `POST`, `GET`, `DELETE` | `/company-profile/logo` | Upload, privately download, and remove company logo |
| `GET`, `POST` | `/departments` | Paginated department list and creation |
| `GET`, `PATCH`, `PUT` | `/departments/{department}` | Read/update a department, including activation |
| `GET`, `POST` | `/positions` | Paginated position list and creation |
| `GET`, `PATCH`, `PUT` | `/positions/{position}` | Read/update a position, including activation |
| `GET`, `POST` | `/work-locations` | Paginated location list and creation |
| `GET`, `PATCH`, `PUT` | `/work-locations/{workLocation}` | Read/update a location, including activation |
| `GET`, `POST` | `/employees` | Paginated employee list and creation |
| `GET`, `PATCH`, `PUT`, `DELETE` | `/employees/{employee}` | Read/update/archive an employee |
| `PATCH` | `/employees/{employee}/status` | Change employee lifecycle status |
| `POST`, `GET`, `DELETE` | `/employees/{employee}/photo` | Upload, privately download, and remove employee photo |
| `GET`, `POST` | `/employees/{employee}/assignments` | Read or append effective-dated assignment history |
| `GET`, `POST` | `/employees/{employee}/contracts` | Read or create employment contracts |
| `GET`, `PATCH`, `PUT` | `/employees/{employee}/contracts/{contract}` | Read/update contract record |
| `GET`, `POST` | `/employees/{employee}/documents` | List or upload private employee documents |
| `GET` | `/employees/{employee}/documents/{document}` | Read document metadata |
| `GET` | `/employees/{employee}/documents/{document}/download` | Privately download document bytes |
| `POST` | `/employees/{employee}/documents/{document}/archive` | Archive document metadata without deleting its file |
| `GET` | `/employees/import/template` | Download CSV template |
| `POST` | `/employees/import` | Atomically import employee CSV |

Collection endpoints support `page` and `per_page` (1–100), plus allowlisted
`search`, `sort`, and `direction` filters. Departments, positions, and locations
accept `is_active`; positions accept `department_id`. Employees accept `status`,
`department_id`, `position_id`, and `work_location_id`. Unknown sort fields are
not used as SQL identifiers.

## Status and data rules

- Organization master records are deactivated with `is_active: false`; they
  have no hard-delete operation.
- Employee numbers and organization codes are normalized to uppercase and
  unique per tenant. A deleted employee number remains reserved.
- Employee profiles do not create or link authentication users.
- HR cannot supply `department_id`, `position_id`, `manager_employee_id`,
  `work_location_id`, or `effective_from` when creating an employee; owners
  retain the existing optional initial assignment fields. HR cannot update,
  import or manage invitations, contracts or documents through these
  permissions. HR may read contract history and non-archived document metadata;
  individual contract/document endpoints and document downloads remain owner-only.
  Employee list, detail, assignment history, contract and document lists and photo responses
  are `Cache-Control: private, no-store`; list and detail contain personal
  fields. Individual work-location reads include location coordinates.
- Lifecycle statuses are `active`, `inactive`, `suspended`, `resigned`, and
  `terminated`. Resigned and terminated are terminal; deleting an employee
  archives it and requires one of these terminal statuses.
- Assignment transfers append a new row and close the previous open assignment
  one day before `effective_from`. Overlap, cross-tenant references, self
  reporting, cycles, and assignments for non-active employees are rejected.
- Contracts use types `permanent`, `fixed_term`, `probation`, `internship`, or
  `freelance`; statuses are `active`, `completed`, or `terminated`. Date ranges
  for one employee cannot overlap; permanent contracts may omit `end_date`.
- Geofence radius is 1–100,000 metres when provided. Latitude is −90 to 90 and
  longitude is −180 to 180; coordinates must be supplied together.
- Successful creates return `201`, reads and updates return `200`, archives and
  deletions return `204`. Validation errors return `422`, and cross-tenant
  resources return `404`.

## Private files

Company logos and employee photos accept JPEG, PNG, or WebP up to 5 MiB.
Employee documents accept PDF, JPEG, PNG, WebP, DOC, or DOCX up to 10 MiB.
Validation uses server-detected MIME type and size. File uploads/imports have
an additional 10-per-minute IP rate limit (the management API is limited to
120 requests/minute per IP). Files are stored on the
private `hr-private` disk. Responses never expose a storage path or public URL;
download endpoints return `Cache-Control: private, no-store` and
`X-Content-Type-Options: nosniff`.

## CSV import

See [the import contract and template columns](../development/phase-2-csv-import.md).
The import is synchronous, limited to 5 MiB/500 data rows, validates every row
before writing, and uses one transaction. Any invalid row returns `422` with
`errors.rows` keyed by physical CSV line number and creates no employees.

## OpenAPI

The combined Phase 1 and Phase 2 contract is maintained in
[openapi.yaml](./openapi.yaml). Employee data fields and privacy classification
are described in the [data dictionary](../database/phase-2-employee-data-dictionary.md).
