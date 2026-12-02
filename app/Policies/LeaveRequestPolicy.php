<?php

namespace App\Policies;

use App\Models\User;
use App\Tenancy\TenantContext;

class LeaveRequestPolicy
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($this->tenantContext->current()->getKey())
                ->wherePivot('role', 'owner')->exists();
    }
}
