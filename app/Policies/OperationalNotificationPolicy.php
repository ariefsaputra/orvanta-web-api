<?php

namespace App\Policies;

use App\Models\OperationalNotification;
use App\Models\User;
use App\Services\OperationalNotificationService;
use App\Tenancy\TenantContext;

class OperationalNotificationPolicy
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly OperationalNotificationService $notifications,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasVerifiedEmail()
            && $user->activeTenants()->whereKey($this->tenantContext->current()->id)->exists();
    }

    public function view(User $user, OperationalNotification $notification): bool
    {
        $tenant = $this->tenantContext->current();

        return $notification->tenant_id === $tenant->id && $notification->recipient_user_id === $user->id
            && $this->notifications->eligibilityFailure($tenant, $notification->employee_id, $user, $notification->recipient_role) === null;
    }

    public function viewDeliveryIssues(User $user): bool
    {
        return $this->viewAny($user)
            && $user->activeTenants()->whereKey($this->tenantContext->current()->id)->wherePivot('role', 'owner')->exists();
    }
}
