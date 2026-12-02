<?php

namespace App\Policies;

use App\Models\AttendanceWorkSchedule;
use App\Models\User;
use App\Tenancy\TenantContext;

class PayrollWorkdayVersionPolicy
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function viewAny(User $user, AttendanceWorkSchedule $schedule): bool
    {
        return $this->isOwner($user, $schedule);
    }

    public function create(User $user, AttendanceWorkSchedule $schedule): bool
    {
        return $this->isOwner($user, $schedule);
    }

    private function isOwner(User $user, AttendanceWorkSchedule $schedule): bool
    {
        $tenantId = $this->tenantContext->current()->getKey();

        return $schedule->tenant_id === $tenantId && $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($tenantId)->wherePivot('role', 'owner')->exists();
    }
}
