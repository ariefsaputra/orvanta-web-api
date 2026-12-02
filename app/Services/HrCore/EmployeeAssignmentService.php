<?php

namespace App\Services\HrCore;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Position;
use App\Models\WorkLocation;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeAssignmentService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly ScheduleTimeResolver $timeResolver,
    ) {}

    /**
     * @return Collection<int, EmployeeAssignment>
     */
    public function history(string $employeeId): Collection
    {
        $employee = $this->employee($employeeId);

        return $employee->assignments()
            ->with(['department', 'position', 'manager', 'workLocation'])
            ->orderByDesc('effective_from')
            ->get();
    }

    public function changeAttendanceLocation(string $employeeId, array $attributes, string $actorId): EmployeeAssignment
    {
        return DB::transaction(function () use ($employeeId, $attributes, $actorId): EmployeeAssignment {
            $employee = $this->employee($employeeId, true);
            $location = WorkLocation::query()->where('tenant_id', $employee->tenant_id)
                ->where('is_active', true)->with('attendanceSettings')
                ->lockForUpdate()->findOrFail($attributes['work_location_id']);
            $timezone = $location->attendanceSettings?->timezone;
            if ($location->latitude === null || $location->longitude === null
                || $location->geofence_radius_meters === null || $location->geofence_radius_meters <= 0
                || $timezone === null || ! $this->timeResolver->isValidIanaTimezone($timezone)) {
                throw ValidationException::withMessages([
                    'work_location_id' => 'The location must be active and have a geofence and attendance timezone.',
                ]);
            }

            $assignment = EmployeeAssignment::query()
                ->where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->whereDate('effective_from', '<=', $attributes['effective_from'])
                ->where(fn ($query) => $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $attributes['effective_from']))
                ->lockForUpdate()->get();
            if ($assignment->count() !== 1) {
                throw ValidationException::withMessages([
                    'effective_from' => 'The employee must have exactly one effective HR assignment.',
                ]);
            }
            $current = $assignment->first();

            return $this->create($employeeId, [
                'department_id' => $current->department_id,
                'position_id' => $current->position_id,
                'manager_employee_id' => $current->manager_employee_id,
                'work_location_id' => $location->id,
                'effective_from' => $attributes['effective_from'],
            ], $actorId, ['work_location_id']);
        });
    }

    public function create(string $employeeId, array $attributes, ?string $actorId = null, ?array $changedFields = null): EmployeeAssignment
    {
        return DB::transaction(function () use ($employeeId, $attributes, $actorId, $changedFields): EmployeeAssignment {
            $employee = $this->employee($employeeId, true);
            if ($employee->status !== 'active') {
                throw ValidationException::withMessages([
                    'employee' => 'Only active employees may receive a new assignment.',
                ]);
            }
            $effectiveFrom = Carbon::parse($attributes['effective_from'])->startOfDay();
            if ($employee->join_date->greaterThan($effectiveFrom)) {
                throw ValidationException::withMessages([
                    'effective_from' => 'An assignment cannot begin before the employee joining date.',
                ]);
            }
            $this->validateRelations($employee, $attributes, $effectiveFrom);

            $openAssignment = EmployeeAssignment::query()
                ->where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->whereNull('effective_to')
                ->lockForUpdate()
                ->first();

            if ($openAssignment !== null) {
                if ($effectiveFrom->lessThanOrEqualTo($openAssignment->effective_from)) {
                    throw ValidationException::withMessages([
                        'effective_from' => 'A new assignment must begin after the current assignment.',
                    ]);
                }
                $openAssignment->effective_to = $effectiveFrom->copy()->subDay()->toDateString();
                $openAssignment->save();
            }

            $overlap = EmployeeAssignment::query()
                ->where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->whereDate('effective_from', '<=', $effectiveFrom->toDateString())
                ->where(fn ($query) => $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom->toDateString()))
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages([
                    'effective_from' => 'The assignment overlaps an existing historical assignment.',
                ]);
            }

            $assignment = EmployeeAssignment::query()->create([
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'department_id' => $attributes['department_id'] ?? null,
                'position_id' => $attributes['position_id'] ?? null,
                'manager_employee_id' => $attributes['manager_employee_id'] ?? null,
                'work_location_id' => $attributes['work_location_id'] ?? null,
                'effective_from' => $effectiveFrom->toDateString(),
            ]);

            $employee->changeEvents()->create([
                'tenant_id' => $employee->tenant_id,
                'actor_user_id' => $actorId,
                'event_type' => 'assignment_changed',
                'changed_fields' => $changedFields ?? array_values(array_filter([
                    'department_id',
                    'position_id',
                    'manager_employee_id',
                    'work_location_id',
                ], fn (string $field): bool => array_key_exists($field, $attributes))),
                'context' => ['effective_from' => $effectiveFrom->toDateString()],
            ]);

            return $assignment->load(['department', 'position', 'manager', 'workLocation']);
        });
    }

    private function validateRelations(Employee $employee, array $attributes, Carbon $effectiveFrom): void
    {
        $tenantId = $employee->tenant_id;
        $department = null;
        if (! empty($attributes['department_id'])) {
            $department = Department::query()->where('tenant_id', $tenantId)
                ->where('is_active', true)->find($attributes['department_id']);
            if ($department === null) {
                throw ValidationException::withMessages(['department_id' => 'The selected department is unavailable.']);
            }
        }

        if (! empty($attributes['position_id'])) {
            $position = Position::query()->where('tenant_id', $tenantId)
                ->where('is_active', true)->find($attributes['position_id']);
            if ($position === null) {
                throw ValidationException::withMessages(['position_id' => 'The selected position is unavailable.']);
            }
            if ($position->department_id !== null && $department?->id !== $position->department_id) {
                throw ValidationException::withMessages(['position_id' => 'The position does not belong to the selected department.']);
            }
        }

        if (! empty($attributes['work_location_id']) && WorkLocation::query()
            ->where('tenant_id', $tenantId)->where('is_active', true)->find($attributes['work_location_id']) === null) {
            throw ValidationException::withMessages(['work_location_id' => 'The selected work location is unavailable.']);
        }

        $managerId = $attributes['manager_employee_id'] ?? null;
        if ($managerId === null) {
            return;
        }

        if ($managerId === $employee->id) {
            throw ValidationException::withMessages(['manager_employee_id' => 'An employee cannot report to themselves.']);
        }

        $manager = Employee::query()->where('tenant_id', $tenantId)->where('status', 'active')->find($managerId);
        if ($manager === null) {
            throw ValidationException::withMessages(['manager_employee_id' => 'The selected manager is unavailable.']);
        }
        if ($manager->join_date->greaterThan($effectiveFrom)) {
            throw ValidationException::withMessages([
                'manager_employee_id' => 'The manager must have joined by the assignment effective date.',
            ]);
        }

        $visited = [];
        while ($manager !== null) {
            if ($manager->id === $employee->id || isset($visited[$manager->id])) {
                throw ValidationException::withMessages(['manager_employee_id' => 'The reporting hierarchy cannot contain a cycle.']);
            }
            $visited[$manager->id] = true;
            $assignment = EmployeeAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $manager->id)
                ->whereDate('effective_from', '<=', $effectiveFrom->toDateString())
                ->where(fn ($query) => $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom->toDateString()))
                ->first();
            $nextManagerId = $assignment?->manager_employee_id;
            $manager = $nextManagerId === null
                ? null
                : Employee::query()->withTrashed()->where('tenant_id', $tenantId)->find($nextManagerId);
        }
    }

    private function employee(string $id, bool $lock = false): Employee
    {
        $query = Employee::query()->where('tenant_id', $this->tenantContext->current()->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }
}
