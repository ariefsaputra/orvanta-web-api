<?php

namespace App\Services\Leave;

use App\Exceptions\LeaveManagementException;
use App\Models\LeaveApprovalWorkflowStep;
use App\Models\LeaveConfigurationEvent;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class LeaveWorkflowService
{
    /**
     * @param  array<string, mixed>  $query
     */
    public function leaveTypes(Tenant $tenant, array $query = []): LengthAwarePaginator
    {
        return LeaveType::query()
            ->where('tenant_id', $tenant->getKey())
            ->orderBy('name')
            ->paginate($this->perPage($query));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function activeLeaveTypes(Tenant $tenant, array $query = []): LengthAwarePaginator
    {
        return LeaveType::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_active', true)
            ->orderBy('name')
            ->paginate($this->perPage($query));
    }

    public function leaveType(Tenant $tenant, string $leaveTypeId): LeaveType
    {
        return LeaveType::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($leaveTypeId)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createLeaveType(Tenant $tenant, User $actor, array $input): LeaveType
    {
        return DB::transaction(function () use ($tenant, $actor, $input): LeaveType {
            $this->lockOwner($tenant, $actor);
            $leaveType = LeaveType::query()->create([
                'tenant_id' => $tenant->getKey(),
                'code' => $input['code'],
                'name' => $input['name'],
                'description' => $input['description'] ?? null,
                'is_active' => $input['is_active'] ?? true,
                'tracks_balance' => $input['tracks_balance'] ?? false,
            ]);

            $this->recordConfigurationEvent($tenant, $actor, 'leave_type_created', [
                'leave_type_id' => $leaveType->getKey(),
                'code' => $leaveType->code,
            ]);

            return $leaveType;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateLeaveType(
        Tenant $tenant,
        User $actor,
        string $leaveTypeId,
        array $input,
    ): LeaveType {
        return DB::transaction(function () use ($tenant, $actor, $leaveTypeId, $input): LeaveType {
            $this->lockOwner($tenant, $actor);
            $leaveType = LeaveType::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($leaveTypeId)
                ->lockForUpdate()
                ->firstOrFail();
            $leaveType->fill($input)->save();

            $this->recordConfigurationEvent($tenant, $actor, 'leave_type_updated', [
                'leave_type_id' => $leaveType->getKey(),
                'changed_fields' => array_keys($input),
            ]);

            return $leaveType->refresh();
        });
    }

    /**
     * @return Collection<int, LeaveApprovalWorkflowStep>
     */
    public function workflow(Tenant $tenant): Collection
    {
        return LeaveApprovalWorkflowStep::query()
            ->with('approver:id,name')
            ->where('tenant_id', $tenant->getKey())
            ->orderBy('step_order')
            ->get();
    }

    /**
     * @param  list<int>  $approverUserIds
     * @return Collection<int, LeaveApprovalWorkflowStep>
     */
    public function replaceWorkflow(Tenant $tenant, User $actor, array $approverUserIds): Collection
    {
        return DB::transaction(function () use ($tenant, $actor, $approverUserIds): Collection {
            $this->lockOwner($tenant, $actor);
            $this->assertActiveOwnerApprovers($tenant, $approverUserIds);

            LeaveApprovalWorkflowStep::query()
                ->where('tenant_id', $tenant->getKey())
                ->lockForUpdate()
                ->get()
                ->each
                ->delete();

            foreach ($approverUserIds as $index => $approverUserId) {
                LeaveApprovalWorkflowStep::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'step_order' => $index + 1,
                    'approver_user_id' => $approverUserId,
                ]);
            }

            $this->recordConfigurationEvent($tenant, $actor, 'approval_workflow_replaced', [
                'approver_user_ids' => array_values($approverUserIds),
            ]);

            return $this->workflow($tenant);
        });
    }

    private function lockOwner(Tenant $tenant, User $actor): void
    {
        $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $actor->getKey())
            ->where('role', 'owner')
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if (
            $user === null
            || ! $user->isActive()
            || $user->email_verified_at === null
            || $membership === null
        ) {
            throw new LeaveManagementException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
        }
    }

    /**
     * @param  list<int>  $approverUserIds
     */
    private function assertActiveOwnerApprovers(Tenant $tenant, array $approverUserIds): void
    {
        $memberships = DB::table('tenant_memberships')
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->where('tenant_memberships.tenant_id', $tenant->getKey())
            ->where('tenant_memberships.role', 'owner')
            ->where('tenant_memberships.status', 'active')
            ->whereIn('tenant_memberships.user_id', $approverUserIds)
            ->where('users.account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->whereNotNull('users.email_verified_at')
            ->lockForUpdate()
            ->pluck('tenant_memberships.user_id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();

        if (count($memberships) !== count($approverUserIds)) {
            throw new LeaveManagementException(
                'INVALID_APPROVER',
                422,
                'Every workflow approver must be an active, verified owner in this tenant.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordConfigurationEvent(
        Tenant $tenant,
        User $actor,
        string $eventType,
        array $payload,
    ): void {
        LeaveConfigurationEvent::query()->create([
            'tenant_id' => $tenant->getKey(),
            'actor_user_id' => $actor->getKey(),
            'event_type' => $eventType,
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function perPage(array $query): int
    {
        return min(max((int) ($query['per_page'] ?? 15), 1), 100);
    }
}
