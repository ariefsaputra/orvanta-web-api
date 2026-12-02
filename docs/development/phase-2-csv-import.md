# Phase 2 — Employee CSV Import

## Contract

- `GET /api/v1/employees/import/template` returns a UTF-8 CSV template.
- `POST /api/v1/employees/import` accepts `multipart/form-data` with a required `file` CSV.
- Import is synchronous. No queue job, partially accepted batch, or Phase 2 import table is created.
- Maximum file size: 5 MiB. Maximum data rows: 500. The first row must contain the documented header names exactly.
- All rows, duplicate employee numbers/emails within the file, existing employee numbers, and referenced organization codes/managers are validated before writes.
- Any error returns `422` with `errors.rows` keyed by CSV line number and **no employee/assignment rows inserted**.
- A valid file commits all employees and optional initial assignments in one database transaction and returns an import summary.

## CSV columns

Required headers:

```text
employee_number,first_name,last_name,join_date
```

Optional headers:

```text
display_name,email,phone,birth_date,gender,address,department_code,position_code,work_location_code,manager_employee_number
```

Date values use `YYYY-MM-DD`; gender is `female`, `male`, `non_binary`, or `prefer_not_to_say` when supplied. Empty optional cells are treated as null. Organization codes resolve only within the selected tenant. A manager may be an existing employee or another employee in the same import. Self-management or any reporting cycle invalidates the affected row(s).

## Atomicity and error example

```json
{
  "message": "The import contains invalid rows.",
  "errors": {
    "rows": {
      "3": ["The employee number is already in use for this tenant."],
      "5": ["The department code does not exist or is inactive."]
    }
  },
  "summary": {
    "rows_seen": 5,
    "valid_rows": 3,
    "invalid_rows": 2,
    "created": 0
  }
}
```

The row numbers are physical CSV line numbers including the header at line 1. Invalid import responses never contain employee records, emails, or file contents. A successful response reports only aggregate counts.

## Security

Only a verified tenant owner may download the template or import. CSV content is parsed as data, not executed; no formulas are evaluated. File content and rows are bounded before allocations/writes. Uploaded content is not retained after processing. An invalid import is reported through sanitized row-level validation messages.
