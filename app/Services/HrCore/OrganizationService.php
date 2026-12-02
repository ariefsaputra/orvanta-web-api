<?php

namespace App\Services\HrCore;

use App\Models\Department;
use App\Models\Position;
use App\Models\WorkLocation;
use App\Services\Attendance\AdditionalLocationAssignmentService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OrganizationService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AdditionalLocationAssignmentService $additionalLocations,
    ) {}

    public function departments(array $filters): LengthAwarePaginator
    {
        $filters = $this->validatedFilters($filters);
        $query = Department::query()->where('tenant_id', $this->tenantId());
        $this->applyCommonFilters($query, $filters, ['code', 'name', 'created_at'], 'name');

        return $query->with('parent')->paginate($this->perPage($filters))->withQueryString();
    }

    public function department(string $id): Department
    {
        return Department::query()->where('tenant_id', $this->tenantId())->with('parent')->findOrFail($id);
    }

    public function createDepartment(array $attributes): Department
    {
        return DB::transaction(function () use ($attributes): Department {
            $attributes['tenant_id'] = $this->tenantId();
            $this->ensureUniqueCode(Department::class, $attributes['code']);
            $this->validateDepartmentParent($attributes['parent_id'] ?? null);

            return Department::query()->create($attributes);
        });
    }

    public function updateDepartment(string $id, array $attributes): Department
    {
        return DB::transaction(function () use ($id, $attributes): Department {
            $department = $this->department($id);
            if (isset($attributes['code'])) {
                $this->ensureUniqueCode(Department::class, $attributes['code'], $id);
            }
            if (array_key_exists('parent_id', $attributes)) {
                $this->validateDepartmentParent($attributes['parent_id'], $id);
            }

            $department->fill($attributes)->save();

            return $department->fresh()->load('parent');
        });
    }

    public function positions(array $filters): LengthAwarePaginator
    {
        $filters = $this->validatedFilters($filters, true);
        $query = Position::query()->where('tenant_id', $this->tenantId());
        $this->applyCommonFilters($query, $filters, ['code', 'name', 'created_at'], 'name');
        if (isset($filters['department_id'])) {
            $query->where('department_id', $filters['department_id']);
        }

        return $query->with('department')->paginate($this->perPage($filters))->withQueryString();
    }

    public function position(string $id): Position
    {
        return Position::query()->where('tenant_id', $this->tenantId())->with('department')->findOrFail($id);
    }

    public function createPosition(array $attributes): Position
    {
        return DB::transaction(function () use ($attributes): Position {
            $attributes['tenant_id'] = $this->tenantId();
            $this->ensureUniqueCode(Position::class, $attributes['code']);
            $this->validateDepartment($attributes['department_id'] ?? null);

            return Position::query()->create($attributes);
        });
    }

    public function updatePosition(string $id, array $attributes): Position
    {
        return DB::transaction(function () use ($id, $attributes): Position {
            $position = $this->position($id);
            if (isset($attributes['code'])) {
                $this->ensureUniqueCode(Position::class, $attributes['code'], $id);
            }
            if (array_key_exists('department_id', $attributes)) {
                $this->validateDepartment($attributes['department_id']);
            }
            $position->fill($attributes)->save();

            return $position->fresh()->load('department');
        });
    }

    public function workLocations(array $filters): LengthAwarePaginator
    {
        $filters = $this->validatedFilters($filters);
        $query = WorkLocation::query()->where('tenant_id', $this->tenantId());
        $this->applyCommonFilters($query, $filters, ['code', 'name', 'created_at'], 'name');

        return $query->paginate($this->perPage($filters))->withQueryString();
    }

    public function workLocation(string $id): WorkLocation
    {
        return WorkLocation::query()->where('tenant_id', $this->tenantId())->findOrFail($id);
    }

    public function createWorkLocation(array $attributes): WorkLocation
    {
        $attributes['tenant_id'] = $this->tenantId();
        $this->ensureUniqueCode(WorkLocation::class, $attributes['code']);

        return WorkLocation::query()->create($attributes);
    }

    public function updateWorkLocation(string $id, array $attributes): WorkLocation
    {
        return DB::transaction(function () use ($id, $attributes): WorkLocation {
            $location = WorkLocation::query()->where('tenant_id', $this->tenantId())
                ->lockForUpdate()->findOrFail($id);
            if (DB::table('attendance_default_configurations')
                ->where('tenant_id', $this->tenantId())->where('work_location_id', $id)->exists()) {
                throw ValidationException::withMessages([
                    'work_location' => 'A location used by an attendance default cannot be changed.',
                ]);
            }
            foreach (['latitude', 'longitude', 'geofence_radius_meters'] as $field) {
                if (array_key_exists($field, $attributes)
                    && (($attributes[$field] === null) !== ($location->$field === null)
                        || ($attributes[$field] !== null && $location->$field !== null
                            && (float) $attributes[$field] !== (float) $location->$field))
                    && $this->additionalLocations->hasCurrentOrFutureAssignments($location)) {
                    throw ValidationException::withMessages([
                        'work_location' => 'A location with current or future attendance assignments cannot change its geofence.',
                    ]);
                }
            }
            if (isset($attributes['code'])) {
                $this->ensureUniqueCode(WorkLocation::class, $attributes['code'], $id);
            }
            $location->fill($attributes)->save();

            return $location->fresh();
        });
    }

    private function validateDepartmentParent(?string $parentId, ?string $departmentId = null): void
    {
        if ($parentId === null) {
            return;
        }

        if ($parentId === $departmentId) {
            throw ValidationException::withMessages(['parent_id' => 'A department cannot be its own parent.']);
        }

        $parent = Department::query()->where('tenant_id', $this->tenantId())->find($parentId);
        if ($parent === null || ! $parent->is_active) {
            throw ValidationException::withMessages(['parent_id' => 'The selected parent department is unavailable.']);
        }

        $visited = [];
        while ($parent !== null) {
            if ($parent->id === $departmentId || isset($visited[$parent->id])) {
                throw ValidationException::withMessages(['parent_id' => 'The department hierarchy cannot contain a cycle.']);
            }
            $visited[$parent->id] = true;
            $parent = $parent->parent_id
                ? Department::query()->where('tenant_id', $this->tenantId())->find($parent->parent_id)
                : null;
        }
    }

    private function validateDepartment(?string $departmentId): void
    {
        if ($departmentId === null) {
            return;
        }
        $department = Department::query()
            ->where('tenant_id', $this->tenantId())
            ->where('is_active', true)
            ->find($departmentId);
        if ($department === null) {
            throw ValidationException::withMessages(['department_id' => 'The selected department is unavailable.']);
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function ensureUniqueCode(string $modelClass, string $code, ?string $exceptId = null): void
    {
        $query = $modelClass::query()->withTrashed()->where('tenant_id', $this->tenantId())->where('code', $code);
        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['code' => 'This code is already in use for the tenant.']);
        }
    }

    private function applyCommonFilters(Builder $query, array $filters, array $sortFields, string $defaultSort): void
    {
        if (! empty($filters['search'])) {
            $search = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('code', 'like', $search)
                ->orWhere('name', 'like', $search));
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOL));
        }

        $sort = in_array($filters['sort'] ?? '', $sortFields, true) ? $filters['sort'] : $defaultSort;
        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sort, $direction);
    }

    private function perPage(array $filters): int
    {
        return min(max((int) ($filters['per_page'] ?? 20), 1), 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedFilters(array $filters, bool $includeDepartment = false): array
    {
        $rules = [
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'sort' => ['sometimes', 'string', 'in:code,name,created_at'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'is_active' => ['sometimes', 'boolean'],
        ];
        if ($includeDepartment) {
            $rules['department_id'] = ['sometimes', 'uuid'];
        }

        return Validator::make($filters, $rules)->validate();
    }

    private function tenantId(): string
    {
        return $this->tenantContext->current()->id;
    }
}
