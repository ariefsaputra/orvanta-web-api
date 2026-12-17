<?php

namespace App\Services\HrCore;

use App\Models\Employee;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeAssignmentService $assignmentService,
        private readonly PrivateHrFileStorage $fileStorage,
    ) {}

    public function employees(array $filters): LengthAwarePaginator
    {
        $filters = Validator::make($filters, [
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'sort' => ['sometimes', 'string', 'in:employee_number,first_name,last_name,join_date,created_at'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'status' => ['sometimes', 'in:active,inactive,suspended,resigned,terminated'],
            'department_id' => ['sometimes', 'uuid'],
            'position_id' => ['sometimes', 'uuid'],
            'work_location_id' => ['sometimes', 'uuid'],
        ])->validate();
        $query = Employee::query()->where('tenant_id', $this->tenantId());

        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $search = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn ($builder) => $builder
                ->where('employee_number', 'like', $search)
                ->orWhere('first_name', 'like', $search)
                ->orWhere('last_name', 'like', $search)
                ->orWhere('display_name', 'like', $search)
                ->orWhere('email', 'like', $search));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['department_id']) || isset($filters['position_id']) || isset($filters['work_location_id'])) {
            $today = now()->toDateString();
            $query->whereHas('assignments', function ($assignment) use ($filters, $today): void {
                $assignment->whereDate('effective_from', '<=', $today)
                    ->where(fn ($builder) => $builder->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today));
                foreach (['department_id', 'position_id', 'work_location_id'] as $field) {
                    if (isset($filters[$field])) {
                        $assignment->where($field, $filters[$field]);
                    }
                }
            });
        }

        $sort = in_array($filters['sort'] ?? '', ['employee_number', 'first_name', 'last_name', 'join_date', 'created_at'], true)
            ? $filters['sort']
            : 'employee_number';
        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return $query->with(['assignments.department', 'assignments.position', 'assignments.manager', 'assignments.workLocation'])
            ->orderBy($sort, $direction)
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 1), 100))
            ->withQueryString();
    }

    public function employee(string $id): Employee
    {
        return Employee::query()->where('tenant_id', $this->tenantId())
            ->with(['assignments.department', 'assignments.position', 'assignments.manager', 'assignments.workLocation'])
            ->findOrFail($id);
    }

    public function create(array $attributes, string $actorId): Employee
    {
        return DB::transaction(function () use ($attributes, $actorId): Employee {
            $assignment = $this->assignmentAttributes($attributes);
            $this->validateAssignmentInput($assignment);
            if (Employee::query()->withTrashed()->where('tenant_id', $this->tenantId())
                ->where('employee_number', $attributes['employee_number'])->exists()) {
                throw ValidationException::withMessages(['employee_number' => 'This employee number is already in use for the tenant.']);
            }
            $employee = Employee::query()->create([
                'tenant_id' => $this->tenantId(),
                ...$this->employeeAttributes($attributes),
            ]);
            $employee->changeEvents()->create([
                'tenant_id' => $employee->tenant_id,
                'actor_user_id' => $actorId,
                'event_type' => 'employee_created',
                'changed_fields' => array_keys($this->employeeAttributes($attributes)),
            ]);
            if ($this->hasAssignmentValues($assignment)) {
                $assignment['effective_from'] ??= $employee->join_date->toDateString();
                $this->assignmentService->create($employee->id, $assignment, $actorId);
            }

            return $this->employee($employee->id);
        });
    }

    public function update(string $id, array $attributes, string $actorId): Employee
    {
        return DB::transaction(function () use ($id, $attributes, $actorId): Employee {
            $employee = Employee::query()->where('tenant_id', $this->tenantId())->lockForUpdate()->findOrFail($id);
            $assignment = $this->assignmentAttributes($attributes);
            $this->validateAssignmentInput($assignment);
            $profile = $this->employeeAttributes($attributes);
            if (isset($profile['employee_number']) && Employee::query()->withTrashed()
                ->where('tenant_id', $employee->tenant_id)
                ->where('employee_number', $profile['employee_number'])
                ->whereKeyNot($employee->id)
                ->exists()) {
                throw ValidationException::withMessages(['employee_number' => 'This employee number is already in use for the tenant.']);
            }

            $employee->fill($profile);
            $changed = array_keys($employee->getDirty());
            $employee->save();
            if ($changed !== []) {
                $employee->changeEvents()->create([
                    'tenant_id' => $employee->tenant_id,
                    'actor_user_id' => $actorId,
                    'event_type' => 'employee_updated',
                    'changed_fields' => $changed,
                ]);
            }
            if ($this->hasAssignmentValues($assignment)) {
                $assignment['effective_from'] ??= now()->toDateString();
                $this->assignmentService->create($employee->id, $assignment, $actorId);
            }

            return $this->employee($employee->id);
        });
    }

    public function changeStatus(string $id, string $status, string $actorId): Employee
    {
        return DB::transaction(function () use ($id, $status, $actorId): Employee {
            $employee = Employee::query()->where('tenant_id', $this->tenantId())->lockForUpdate()->findOrFail($id);
            if (in_array($employee->status, ['resigned', 'terminated'], true) && $employee->status !== $status) {
                throw ValidationException::withMessages(['status' => 'A resigned or terminated employee cannot be reactivated or assigned a different terminal status.']);
            }
            if ($employee->status !== $status) {
                $oldStatus = $employee->status;
                $employee->status = $status;
                $employee->save();
                $employee->changeEvents()->create([
                    'tenant_id' => $employee->tenant_id,
                    'actor_user_id' => $actorId,
                    'event_type' => 'status_changed',
                    'changed_fields' => ['status'],
                    'context' => ['from' => $oldStatus, 'to' => $status],
                ]);
            }

            return $this->employee($employee->id);
        });
    }

    public function archive(string $id, string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $employee = Employee::query()->where('tenant_id', $this->tenantId())->lockForUpdate()->findOrFail($id);
            if (! in_array($employee->status, ['resigned', 'terminated'], true)) {
                throw ValidationException::withMessages(['employee' => 'Only resigned or terminated employees can be archived.']);
            }
            if ($employee->contracts()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['employee' => 'An employee with an active contract cannot be archived.']);
            }

            $employee->changeEvents()->create([
                'tenant_id' => $employee->tenant_id,
                'actor_user_id' => $actorId,
                'event_type' => 'employee_archived',
            ]);
            $employee->delete();
        });
    }

    public function storePhoto(string $id, UploadedFile $file): Employee
    {
        $employee = $this->employee($id);
        $path = $this->fileStorage->store($file, 'tenants/'.$employee->tenant_id.'/employees/'.$employee->id.'/photo');
        try {
            [$updatedEmployee, $oldPath] = DB::transaction(function () use ($employee, $path): array {
                $locked = Employee::query()->where('tenant_id', $employee->tenant_id)->lockForUpdate()->findOrFail($employee->id);
                $oldPath = $locked->profile_photo_path;
                $locked->profile_photo_path = $path;
                $locked->save();

                return [$this->employee($locked->id), $oldPath];
            });
        } catch (\Throwable $exception) {
            $this->fileStorage->delete($path);
            throw $exception;
        }

        if ($oldPath !== null && $oldPath !== $path) {
            $this->fileStorage->delete($oldPath);
        }

        return $updatedEmployee;
    }

    public function deletePhoto(string $id): void
    {
        $employee = $this->employee($id);
        $path = $employee->profile_photo_path;
        $employee->profile_photo_path = null;
        $employee->save();
        if ($path !== null) {
            $this->fileStorage->delete($path);
        }
    }

    public function photoPath(string $id): string
    {
        $path = $this->employee($id)->profile_photo_path;
        if ($path === null || ! Storage::disk('hr-private')->exists($path)) {
            abort(404, 'The employee photo is not available.');
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeAttributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip([
            'employee_number', 'first_name', 'last_name', 'display_name', 'email',
            'phone', 'birth_date', 'gender', 'address', 'join_date',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function assignmentAttributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip([
            'department_id', 'position_id', 'manager_employee_id', 'work_location_id', 'effective_from',
        ]));
    }

    private function hasAssignmentValues(array $attributes): bool
    {
        foreach (['department_id', 'position_id', 'manager_employee_id', 'work_location_id'] as $field) {
            if (array_key_exists($field, $attributes)) {
                return true;
            }
        }

        return false;
    }

    private function validateAssignmentInput(array $attributes): void
    {
        if (array_key_exists('effective_from', $attributes) && ! $this->hasAssignmentValues($attributes)) {
            throw ValidationException::withMessages([
                'effective_from' => 'An effective date requires at least one assignment field.',
            ]);
        }
    }

    private function tenantId(): string
    {
        return $this->tenantContext->current()->id;
    }
}
