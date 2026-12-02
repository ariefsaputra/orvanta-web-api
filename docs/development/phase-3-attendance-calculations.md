# Phase 3 — Attendance Calculation Rules

Status: partial. Schedule timezone resolution, occurrence materialization, clock-in/out, late/early outcomes, work-minute calculations, and break deductions are implemented. Scheduler-driven absent/missing-clock-out transitions, recap aggregation, and corrections remain design-only.

## Time sources and boundaries

- Employee attendance commands require a verified active user, active same-tenant `employee` membership, and active employee-account link. New clock-in and occurrence creation also require active employment. No client-supplied employee ID participates in identity or calculation selection.
- Deactivation, resignation, termination, or archive blocks new clock-in and invitation acceptance; it does not recalculate or delete prior records. An inactive employee may clock out only a previously open record and may read own history while account, membership, and link remain active. Membership/link revocation or user-account disablement blocks both history access and commands independently of historical calculation state.
- Persist accepted event instants in UTC with microsecond precision. API instants use RFC 3339 and `Z`.
- Determine `work_date` and schedule wall-clock times in the IANA timezone configured for the effective work location. `company_profiles.timezone` is only a suggested initialization source, not a substitute for branch timezone configuration.
- The server resolves the effective HR Core assignment and schedule assignment for a candidate local date, then selects the schedule's shift for that date's local weekday. An occurrence is materialized only for an active scheduled working day; no effective schedule/shift means no occurrence and no attendance row.
- A work date is the local calendar date on which the scheduled shift starts. It is the unique occurrence key `(tenant_id, employee_id, work_date)`, even if the shift crosses UTC midnight or the employee later clocks out on the next local calendar date. One employee cannot have two occurrences for that work date; split shifts are unsupported. Breaks are intervals within the shift, and overtime does not create another occurrence.
- The server's trusted clock determines `clocked_in_at` and `clocked_out_at`. `captured_at` from the device is only checked for freshness and never used to backdate a punch.
- Clock-in is resolved to the server-derived occurrence. Clock-out selects the same employee's existing open occurrence, not an occurrence for the current date. Both event timestamps are persisted in UTC and displayed against the occurrence's saved location timezone and `work_date`.
- Company or device timezone changes do not reinterpret a persisted attendance snapshot.

The implemented `ScheduleTimeResolver` resolves local fixed-shift instants in the location's IANA timezone. Spring-forward gaps advance to the first valid instant; fall-back folds choose the earlier instant. The schedule resolver uses the shift-start date as `work_date` and adds one local date for overnight shift ends. Attendance records snapshot the selected timezone and UTC boundaries; no existing attendance snapshot is recalculated from later configuration changes.

## Fixed schedule instants

For a fixed shift:

1. Combine the local work date and shift local start time in the location timezone.
2. Resolve local end date using `ends_next_day`; the end must be after the start.
3. Convert both instants to UTC and persist the local values, zone identifier, UTC instants, and calculation-rule snapshot.
4. On a daylight-saving spring-forward gap, advance the scheduled local instant to the first valid instant. On a fall-back ambiguity, choose the earlier occurrence (first offset in chronological order). Record the resulting UTC instants; do not re-resolve historical records.

Schedule validation rejects invalid/unsupported timezone identifiers, impossible end ordering, and break intervals outside the shift's elapsed time.

## Flexible schedule instants

A flexible shift defines:

- Earliest and latest permitted local start.
- A core-hours interval during which attendance is mandatory.
- Required work minutes.
- Break intervals relative to the effective start.

The employee may clock in from `earliest_start - early_clock_in_minutes` through `latest_start + late_clock_in_cutoff_minutes`. `latest_start` is the punctuality threshold, not the last allowed instant; a clock-in after it is late by elapsed minutes beyond latest-start plus grace. The effective scheduled start is the server clock-in, and target end is start plus required work minutes plus unpaid planned break duration. Core-hour coverage is verified against the actual interval. The client cannot choose the shift, target duration, or end time.

For flexible arrival, `late` is true when the server clock-in is later than `latest_start + late_grace_minutes`; positive late minutes are the ceiling of elapsed minutes after that grace deadline.

Flexible shifts crossing a DST transition use elapsed UTC minutes for required work duration; local core-hour checks use the saved location timezone.

## Arrival and departure outcomes

For fixed shifts:

```text
arrival_grace_deadline = scheduled_start_at + late_grace_minutes
arrival_status = late iff clocked_in_at > arrival_grace_deadline
late_minutes = max(0, ceil((clocked_in_at - arrival_grace_deadline) / 60 seconds))

departure_grace_deadline = scheduled_end_at - early_departure_grace_minutes
departure_status = early iff clocked_out_at < departure_grace_deadline
early_departure_minutes = max(0, ceil((departure_grace_deadline - clocked_out_at) / 60 seconds))
```

The API returns minute values as non-negative integers and stores only calculated values plus the rule snapshot used. Any positive lateness/early departure after grace is rounded up to one minute. Policy must define whether grace is applied before reporting late/early; this proposal treats grace as a threshold, not credited work time.

For clock eligibility, fixed shifts accept a clock-in from `scheduled_start - early_clock_in_minutes` through `scheduled_start + late_clock_in_cutoff_minutes`. The upper boundary is inclusive. A clock-in later than that is rejected; the occurrence remains scheduled until its closure instant, at which point it can become absent. Flexible shifts use the start-window rule above and the same tenant late-cutoff duration measured from `latest_start`.

## Worked minutes and breaks

For a completed record:

```text
elapsed_minutes = floor((clocked_out_at - clocked_in_at) / 60 seconds)
unpaid_break_minutes = sum(overlap_minutes(actual_interval, each_unpaid_scheduled_break))
worked_minutes = max(0, elapsed_minutes - unpaid_break_minutes)
```

Subtract elapsed UTC time once, across midnight, then subtract the overlap with each snapshotted planned unpaid-break interval converted from the occurrence's local shift-start instant. Never split the shift into per-calendar-date work segments or add the next date's duration a second time. Break intervals are planned schedule intervals, not observed break punches. Paid breaks are included in work duration. Overlap is clipped to the actual in/out interval, so arriving late or leaving early does not deduct an unworked break. Overlapping break definitions are rejected when a schedule is saved.

Phase 3 does not calculate overtime eligibility or pay. Worked duration is an attendance measure only and must not be interpreted by clients as payroll-approved hours.

## Missing and absent states

- `absent`: a scheduled occurrence with no clock-in after the configured closure instant (`scheduled_end_at + missing_clock_out_grace`).
- `missing_clock_out`: a record with clock-in but no clock-out after that same configured closure instant.
- Until closure, the occurrence remains `scheduled` or `clocked_in`; no absence is inferred early.
- `clock_out` is accepted only through the closure instant; after that the occurrence is terminal and needs a correction request. Compare against the same snapshotted UTC closure instant under a row lock to prevent scheduler/punch races.
- The scheduler uses UTC comparisons against snapshotted instants, updates only eligible non-terminal rows under lock, and appends a system event.
- A late network retry after terminal closure is not accepted as a punch. The employee can submit an adjustment request with proposed time and reason.
- Scheduler reruns are idempotent and do not duplicate events or reopen terminal records.
- `absent` is calculated once for the occurrence's saved local `work_date`; the next calendar date does not create a replacement occurrence for an overnight shift.

## Geofence calculation

Use the WGS-84 haversine great-circle distance from the reported observation to the snapshotted work-location center. Store the server-computed distance and location-validation outcome. Latitude/longitude are validated for numeric range; GPS accuracy must be a non-negative finite value within the policy maximum.

```text
inside_geofence iff distance_meters <= configured_radius_meters
```

Do not add reported accuracy to the allowed radius. If reported accuracy exceeds policy, reject as `GPS_ACCURACY_TOO_LOW` (the accuracy number is too large/uncertain) and request a new observation. Geofence radius and center are the HR Core work-location values snapshotted for the scheduled occurrence. Boundary comparisons use unrounded internal precision; display distance may be rounded.

The point/accuracy is client-supplied evidence. The server can prove how it validated the supplied point; it cannot prove that the mobile operating system supplied a genuine GPS fix.

## Snapshot, rounding, and recalculation

- Store timestamps and computed numeric values before rounding. Derive integer minute counters using the formulas above.
- Snapshot shift grace, type, break schedule, timezone, location center/radius, and relevant policy values on the dated record.
- Never recalculate completed/historical records from a subsequently edited master shift, work location, timezone, or policy.
- Corrections are proposed values only in Phase 3. No report substitutes proposed values for accepted values.
- A correction request references the original attendance record/occurrence ID. It cannot change `tenant_id`, `employee_id`, `work_date`, schedule assignment, shift, location, or the occurrence's identity.
- A future approved correction must append an adjustment/audit event and a new calculated result/version; it must not overwrite original raw clock events.

## Required edge-case tests

Include exact grace boundaries, one second before/after thresholds, regular and flexible shifts, scheduled breaks, cross-midnight overnight shifts with clock-out on the next local date, partial/unworked breaks, paid/unpaid breaks, late arrival, early departure, clock-in/out outside bounds, DST gap and fold, flexible start/core-hours windows, non-monotonic timestamps, absence, missing clock-out, closure worker retries, idempotent duplicate requests, correction requests preserving occurrence identity, and schedule/location/policy edits after occurrence creation. Include no-schedule and schedule-effective-date changes, and identical UTC instants evaluated at locations with different IANA timezones.
