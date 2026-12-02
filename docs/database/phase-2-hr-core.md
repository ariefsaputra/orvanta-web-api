# Phase 2 — HR Core Database Design

## Design principles

- Shared MySQL schema, with `InnoDB` tenant-owned tables and UUID business identifiers.
- Each tenant-owned row stores `tenant_id`.
- Composite foreign keys include `tenant_id` and the referenced UUID, preventing cross-tenant links at the database layer.
- Phase 1 migrations remain unchanged. New reversible migrations create only Phase 2 tables.
- Sensitive files are outside the public web root. No storage path or signed/public URL is persisted in API-visible resources.
- Soft deletion applies only to employees and organization master data where a business record may be archived. Assignments are append-preserving; a transfer closes the previous open range. Contracts can be updated but cannot be deleted; changed field names and status transitions are recorded in employee change events.

## ERD

```mermaid
erDiagram
    TENANTS ||--|| COMPANY_PROFILES : has
    TENANTS ||--o{ DEPARTMENTS : owns
    DEPARTMENTS o|--o{ DEPARTMENTS : parent_of
    DEPARTMENTS o|--o{ POSITIONS : categorizes
    TENANTS ||--o{ POSITIONS : owns
    TENANTS ||--o{ WORK_LOCATIONS : owns
    TENANTS ||--o{ EMPLOYEES : owns
    EMPLOYEES ||--o{ EMPLOYEE_ASSIGNMENTS : history
    DEPARTMENTS o|--o{ EMPLOYEE_ASSIGNMENTS : assigned
    POSITIONS o|--o{ EMPLOYEE_ASSIGNMENTS : assigned
    WORK_LOCATIONS o|--o{ EMPLOYEE_ASSIGNMENTS : assigned
    EMPLOYEES o|--o{ EMPLOYEE_ASSIGNMENTS : manages
    EMPLOYEES ||--o{ EMPLOYMENT_CONTRACTS : contracts
    EMPLOYEES ||--o{ EMPLOYEE_DOCUMENTS : documents
    EMPLOYEES ||--o{ EMPLOYEE_CHANGE_EVENTS : changes

    TENANTS {
        uuid id PK
        string name
    }
    COMPANY_PROFILES {
        uuid tenant_id PK, FK
        string company_code UK_tenant
        string legal_name
        text address
        string email
        string phone
        string industry
        string business_type
        string company_status
        string timezone
        string logo_path
    }
    DEPARTMENTS {
        uuid id PK
        uuid tenant_id FK
        string code UK_tenant
        string name
        uuid parent_id FK_tenant
        boolean is_active
        timestamp deleted_at
    }
    POSITIONS {
        uuid id PK
        uuid tenant_id FK
        string code UK_tenant
        string name
        uuid department_id FK_tenant
        boolean is_active
        timestamp deleted_at
    }
    WORK_LOCATIONS {
        uuid id PK
        uuid tenant_id FK
        string code UK_tenant
        string name
        decimal latitude
        decimal longitude
        unsigned_integer geofence_radius_meters
        boolean is_active
        timestamp deleted_at
    }
    EMPLOYEES {
        uuid id PK
        uuid tenant_id FK
        string employee_number UK_tenant
        string first_name
        string last_name
        string display_name
        string email
        string phone
        date birth_date
        string gender
        text address
        string profile_photo_path
        date join_date
        string status
        timestamp deleted_at
    }
    EMPLOYEE_ASSIGNMENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK_tenant
        uuid department_id FK_tenant
        uuid position_id FK_tenant
        uuid manager_employee_id FK_tenant
        uuid work_location_id FK_tenant
        date effective_from
        date effective_to
    }
    EMPLOYMENT_CONTRACTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK_tenant
        string contract_number UK_tenant
        string contract_type
        date start_date
        date end_date
        string status
        text notes
    }
    EMPLOYEE_DOCUMENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK_tenant
        string document_type
        string title
        string original_filename
        string storage_path
        string mime_type
        unsigned_integer size_bytes
        bigint uploaded_by_user_id FK
        timestamp archived_at
    }
    EMPLOYEE_CHANGE_EVENTS {
        uuid id PK
        uuid tenant_id FK
        uuid employee_id FK_tenant
        bigint actor_user_id FK
        string event_type
        json changed_fields
        json context
        timestamp created_at
    }
```

ER relationships from an employee assignment to manager and organizational entities are tenant-aware composite FKs. The `context`/`changed_fields` event fields omit prior/new personal-data values.

## Table and constraint summary

| Table | Tenant-owned | Constraints and lifecycle |
|---|---|---|
| `company_profiles` | Yes; `tenant_id` is PK/FK | One-to-one with existing `tenants`; company code unique per tenant; display name stays in `tenants.name`. |
| `departments` | Yes | Unique `(tenant_id, code)`; parent is optional, same-tenant FK; soft delete; hierarchy cycles prevented in service. |
| `positions` | Yes | Unique `(tenant_id, code)`; optional same-tenant department; soft delete. |
| `work_locations` | Yes | Unique `(tenant_id, code)`; latitude/longitude decimal; radius integer in validated operational range; soft delete. |
| `employees` | Yes | Unique `(tenant_id, employee_number)`; soft delete; status and optional profile values; no user account FK. |
| `employee_assignments` | Yes | Same-tenant employee/department/position/manager/location FKs; effective-dated, non-overlapping; transfer closes the previous range and appends a row. |
| `employment_contracts` | Yes | Same-tenant employee FK; unique contract number per tenant; non-overlapping dates; update history recorded by field name; no delete API. No salary/payroll fields. |
| `employee_documents` | Yes | Same-tenant employee FK; randomized private path; metadata and archive timestamp; never public URL. |
| `employee_change_events` | Yes | Same-tenant employee FK; actor FK nullable on user deletion; append-only event metadata; no personal before/after values. |

Indexes include tenant lookup, tenant/code and tenant/employee-number uniqueness, date-window lookup by tenant/employee, and tenant/employee event ordering.

## Migration and rollback safety

Phase 2 migrations add only the tables above. Existing tenants receive a default profile in the Phase 2 organization migration; new tenants receive one inside the Phase 1 registration transaction through the application service. The Phase 1 tenant schema is unchanged. Down migrations drop Phase 2 tables only, in reverse FK order; they never drop or rewrite Phase 1 tables. Any employee files remain a separately managed private-storage concern and are not deleted by schema rollback.

Migration execution in development/staging/production requires a separate reviewed deployment procedure. During this implementation, migrations are run only through PHPUnit's SQLite `:memory:` connection. MySQL DDL, locking, composite-FK, charset, and index behavior must be validated on a separately provisioned disposable MySQL instance before deployment; no persistent database is a test target.

## Limits

History tables preserve organizational assignments, contract records, and change-event metadata. They are operational business history, not a fully immutable compliance audit ledger. Retention and privacy requirements for employee files and HR records must be approved before production deployment.
