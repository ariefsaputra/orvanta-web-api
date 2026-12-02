<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EmployeeSalaryService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function history(User $actor, string $employeeId, int $perPage): LengthAwarePaginator
    {
        $employee = $this->employee($employeeId);
        Gate::forUser($actor)->authorize('viewAny', [EmployeeSalary::class, $employee]);

        return EmployeeSalary::query()->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)->orderByDesc('effective_date')
            ->orderByDesc('revision')->paginate(min(max($perPage, 1), 100));
    }

    /** @param array{effective_date: string, monthly_amount: string} $input */
    public function create(User $actor, string $employeeId, array $input): EmployeeSalary
    {
        return DB::transaction(function () use ($actor, $employeeId, $input): EmployeeSalary {
            $tenantId = $this->tenantContext->current()->getKey();
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $membership = DB::table('tenant_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $user->getKey())->where('role', 'owner')
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($membership !== null && $user->isActive() && $user->hasVerifiedEmail(), 403);
            $employee = $this->employee($employeeId, true);
            Gate::forUser($user)->authorize('create', [EmployeeSalary::class, $employee]);
            $last = EmployeeSalary::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)
                ->whereDate('effective_date', $input['effective_date'])->orderByDesc('revision')->lockForUpdate()->first();
            $salary = EmployeeSalary::query()->create([
                'tenant_id' => $tenantId,
                'employee_id' => $employee->id,
                'effective_date' => $input['effective_date'],
                'revision' => ($last?->revision ?? 0) + 1,
                'monthly_amount' => $input['monthly_amount'],
                'created_by_user_id' => $user->id,
            ]);
            $employee->changeEvents()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $user->id,
                'event_type' => 'salary_recorded',
                'changed_fields' => ['monthly_amount'],
                'context' => ['salary_id' => $salary->id, 'effective_date' => $input['effective_date'], 'revision' => $salary->revision],
            ]);

            return $salary;
        }, attempts: 3);
    }

    private function employee(string $id, bool $lock = false): Employee
    {
        $query = Employee::query()->where('tenant_id', $this->tenantContext->current()->getKey());
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }
}
