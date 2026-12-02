<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;
use App\Tenancy\TenantContext;

class EmployeeSalaryPolicy
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function viewAny(User $user, Employee $employee): bool
    {
        return $this->isOwner($user, $employee);
    }

    public function create(User $user, Employee $employee): bool
    {
        return $this->isOwner($user, $employee);
    }

    private function isOwner(User $user, Employee $employee): bool
    {
        $tenantId = $this->tenantContext->current()->getKey();

        return $employee->tenant_id === $tenantId
            && $user->isActive()
            && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($tenantId)->wherePivot('role', 'owner')->exists();
    }
}
