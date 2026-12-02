<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;

class PayslipPolicy
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeUserLinkService $links,
        private readonly ScheduleTimeResolver $timeResolver,
    ) {}

    public function listAny(User $user): bool
    {
        $tenantId = $this->tenantContext->current()->getKey();

        return $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($tenantId)->wherePivotIn('role', ['owner', 'hr'])->exists();
    }

    public function manage(User $user, Employee $employee): bool
    {
        $tenantId = $this->tenantContext->current()->getKey();

        return $employee->tenant_id === $tenantId && $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($tenantId)->wherePivot('role', 'owner')->exists();
    }

    public function viewOwn(User $user, Payslip $payslip): bool
    {
        $tenant = $this->tenantContext->current();
        $link = $this->links->currentForUser($tenant, $user);
        $timezone = $tenant->companyProfile?->timezone;

        return $user->isActive() && $user->hasVerifiedEmail() && $payslip->tenant_id === $tenant->id
            && $payslip->status === 'published' && $link !== null && $link->employee_id === $payslip->employee_id
            && is_string($timezone) && $this->timeResolver->isValidIanaTimezone($timezone)
            && $link->effective_from->toDateString() <= now($timezone)->toDateString();
    }
}
