<?php

namespace App\Policies;

use App\Models\User;
use App\Tenancy\TenantContext;

class AttendanceRecordPolicy
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function viewAny(User $user): bool
    {
        $tenantId = $this->tenantContext->current()->getKey();

        return $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($tenantId)->wherePivotIn('role', ['owner', 'hr'])->exists();
    }
}
