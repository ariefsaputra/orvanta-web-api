<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

class AttendanceReportService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /** @param array<string, mixed> $filters */
    public function records(User $user, array $filters): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize('viewAny', AttendanceRecord::class);
        $query = AttendanceRecord::query()->where('tenant_id', $this->tenantContext->current()->getKey())
            ->whereNotNull('clocked_in_at')
            ->whereDate('work_date', '>=', $filters['from'])
            ->whereDate('work_date', '<=', $filters['to'])
            ->with(['employee' => fn ($query) => $query->withTrashed(), 'workLocation', 'shift']);

        foreach (['employee_id', 'work_location_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        return $query->orderByDesc('work_date')->orderBy('employee_id')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
    }
}
