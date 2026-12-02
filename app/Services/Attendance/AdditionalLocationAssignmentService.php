<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeAttendanceLocationAssignment;
use App\Models\WorkLocation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AdditionalLocationAssignmentService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly ScheduleTimeResolver $timeResolver,
    ) {}

    public function hasCurrentOrFutureAssignments(WorkLocation $location): bool
    {
        $location->loadMissing('attendanceSettings');
        $timezone = $location->attendanceSettings?->timezone;
        $query = EmployeeAttendanceLocationAssignment::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('work_location_id', $location->id)
            ->whereNull('archived_at');
        if ($timezone !== null && $this->timeResolver->isValidIanaTimezone($timezone)) {
            $today = Carbon::now($timezone)->toDateString();
            $query->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today));
        }

        return $query->exists();
    }

    /** @param array{work_location_id: string, effective_from: string, effective_to?: ?string} $attributes */
    public function create(string $employeeId, array $attributes, int $actorId): EmployeeAttendanceLocationAssignment
    {
        return DB::transaction(function () use ($employeeId, $attributes, $actorId): EmployeeAttendanceLocationAssignment {
            $employee = $this->employee($employeeId);
            if ($employee->status !== 'active') {
                throw ValidationException::withMessages(['employee' => 'The employee must be active.']);
            }
            $location = $this->location($attributes['work_location_id']);
            $period = $this->validatePeriod($attributes['effective_from'], $attributes['effective_to'] ?? null, $location);
            $this->assertNoOverlap($employee, $location, $period['effective_from'], $period['effective_to']);
            $assignment = EmployeeAttendanceLocationAssignment::query()->create([
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'work_location_id' => $location->id,
                ...$period,
                'created_by_user_id' => $actorId,
            ]);
            $this->audit($employee, $actorId, 'attendance_location_assigned', $assignment, null);

            return $assignment->load('workLocation.attendanceSettings');
        });
    }

    /** @param array{effective_from?: string, effective_to?: ?string} $attributes */
    public function update(string $employeeId, string $assignmentId, array $attributes, int $actorId): EmployeeAttendanceLocationAssignment
    {
        return DB::transaction(function () use ($employeeId, $assignmentId, $attributes, $actorId): EmployeeAttendanceLocationAssignment {
            $employee = $this->employee($employeeId);
            $assignment = $this->assignment($employee, $assignmentId);
            $location = $this->location($assignment->work_location_id);
            $today = Carbon::now($location->attendanceSettings->timezone)->toDateString();
            if ($assignment->archived_at !== null || $assignment->effective_from->toDateString() <= $today) {
                throw ValidationException::withMessages(['assignment' => 'Only future assignments can be changed.']);
            }
            $period = $this->validatePeriod(
                $attributes['effective_from'] ?? $assignment->effective_from->toDateString(),
                array_key_exists('effective_to', $attributes) ? $attributes['effective_to'] : $assignment->effective_to?->toDateString(),
                $location,
            );
            $this->assertNoOverlap($employee, $location, $period['effective_from'], $period['effective_to'], $assignment->id);
            $before = $this->snapshot($assignment);
            $assignment->fill($period)->save();
            $this->audit($employee, $actorId, 'attendance_location_updated', $assignment, $before);

            return $assignment->load('workLocation.attendanceSettings');
        });
    }

    public function archive(string $employeeId, string $assignmentId, int $actorId): EmployeeAttendanceLocationAssignment
    {
        return DB::transaction(function () use ($employeeId, $assignmentId, $actorId): EmployeeAttendanceLocationAssignment {
            $employee = $this->employee($employeeId);
            $assignment = $this->assignment($employee, $assignmentId);
            if ($assignment->archived_at !== null) {
                return $assignment->load('workLocation.attendanceSettings');
            }
            if (AttendanceRecord::query()->where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)->where('status', 'clocked_in')->exists()) {
                throw new AttendanceCommandException('OPEN_OCCURRENCE_EXISTS', 409, 'An open attendance occurrence must be completed first.');
            }
            $before = $this->snapshot($assignment);
            $assignment->archived_at = Carbon::now('UTC');
            $assignment->save();
            $this->audit($employee, $actorId, 'attendance_location_archived', $assignment, $before);

            return $assignment->load('workLocation.attendanceSettings');
        });
    }

    private function employee(string $id): Employee
    {
        return Employee::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->lockForUpdate()->findOrFail($id);
    }

    private function assignment(Employee $employee, string $id): EmployeeAttendanceLocationAssignment
    {
        return EmployeeAttendanceLocationAssignment::query()->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)->lockForUpdate()->findOrFail($id);
    }

    private function location(string $id): WorkLocation
    {
        $location = WorkLocation::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->with('attendanceSettings')->lockForUpdate()->findOrFail($id);
        $timezone = $location->attendanceSettings?->timezone;
        if (! $location->is_active || $location->latitude === null || $location->longitude === null
            || $location->geofence_radius_meters === null || $location->geofence_radius_meters <= 0
            || $timezone === null || ! $this->timeResolver->isValidIanaTimezone($timezone)) {
            throw ValidationException::withMessages(['work_location_id' => 'The location must be active and have a valid geofence and timezone.']);
        }

        return $location;
    }

    /** @return array{effective_from: string, effective_to: ?string} */
    private function validatePeriod(string $from, ?string $to, WorkLocation $location): array
    {
        $period = Validator::make(['effective_from' => $from, 'effective_to' => $to], [
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ])->validate();
        if ($from < Carbon::now($location->attendanceSettings->timezone)->toDateString()) {
            throw ValidationException::withMessages(['effective_from' => 'The start date must not be in the past at the location.']);
        }

        return $period;
    }

    private function assertNoOverlap(Employee $employee, WorkLocation $location, string $from, ?string $to, ?string $except = null): void
    {
        $query = EmployeeAttendanceLocationAssignment::query()->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)->where('work_location_id', $location->id)
            ->whereNull('archived_at')
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from));
        if ($to !== null) {
            $query->where('effective_from', '<=', $to);
        }
        if ($except !== null) {
            $query->where('id', '!=', $except);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['effective_from' => 'The assignment overlaps an existing assignment for this location.']);
        }
    }

    /** @param array<string, string|null>|null $before */
    private function audit(Employee $employee, int $actorId, string $type, EmployeeAttendanceLocationAssignment $assignment, ?array $before): void
    {
        $employee->changeEvents()->create([
            'tenant_id' => $employee->tenant_id,
            'actor_user_id' => $actorId,
            'event_type' => $type,
            'changed_fields' => ['work_location_id', 'effective_from', 'effective_to', 'archived_at'],
            'context' => ['assignment_id' => $assignment->id, 'before' => $before, 'after' => $this->snapshot($assignment)],
        ]);
    }

    /** @return array<string, string|null> */
    private function snapshot(EmployeeAttendanceLocationAssignment $assignment): array
    {
        return [
            'work_location_id' => $assignment->work_location_id,
            'effective_from' => $assignment->effective_from->toDateString(),
            'effective_to' => $assignment->effective_to?->toDateString(),
            'archived_at' => $assignment->archived_at?->toISOString(),
        ];
    }
}
