<?php

namespace App\Services\Leave;

use App\Exceptions\LeaveManagementException;
use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\LeaveApprovalWorkflowStep;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApprovalStep;
use App\Models\LeaveRequestEvent;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Services\OperationalNotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LeaveRequestService
{
    public function __construct(
        private readonly EmployeeUserLinkService $employeeUserLinks,
        private readonly LeaveBalanceService $leaveBalances,
        private readonly OperationalNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     */
    public function employeeRequests(User $user, Tenant $tenant, array $query = []): LengthAwarePaginator
    {
        [$employee] = $this->readEmployee($user, $tenant);

        return LeaveRequest::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->with(['leaveType', 'approvalSteps'])
            ->orderByDesc('submitted_at')
            ->paginate($this->perPage($query));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function ownerRequests(Tenant $tenant, array $query = []): LengthAwarePaginator
    {
        return LeaveRequest::query()
            ->where('tenant_id', $tenant->getKey())
            ->with(['leaveType', 'approvalSteps', 'employee' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('submitted_at')
            ->paginate($this->perPage($query));
    }

    public function employeeRequest(User $user, Tenant $tenant, string $leaveRequestId): LeaveRequest
    {
        [$employee] = $this->readEmployee($user, $tenant);

        return $this->requestQuery($tenant)
            ->where('employee_id', $employee->getKey())
            ->whereKey($leaveRequestId)
            ->firstOrFail();
    }

    public function ownerRequest(Tenant $tenant, string $leaveRequestId): LeaveRequest
    {
        return $this->requestQuery($tenant)
            ->with(['employee' => fn ($query) => $query->withTrashed()])
            ->whereKey($leaveRequestId)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(
        User $authenticatedUser,
        Tenant $tenant,
        array $input,
    ): LeaveRequest {
        return DB::transaction(function () use ($authenticatedUser, $tenant, $input): LeaveRequest {
            [$user, $employee] = $this->lockEmployeePrincipal($authenticatedUser, $tenant);

            $leaveType = LeaveType::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($input['leave_type_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if ($leaveType === null) {
                throw new LeaveManagementException(
                    'LEAVE_TYPE_NOT_FOUND',
                    404,
                    'The requested leave type is not available.',
                );
            }

            $workflow = LeaveApprovalWorkflowStep::query()
                ->where('tenant_id', $tenant->getKey())
                ->orderBy('step_order')
                ->lockForUpdate()
                ->get();

            if ($workflow->isEmpty()) {
                throw new LeaveManagementException(
                    'APPROVAL_WORKFLOW_NOT_CONFIGURED',
                    409,
                    'A leave approval workflow must be configured before requests can be submitted.',
                );
            }

            $this->assertWorkflowApproversActive($tenant, $workflow->pluck('approver_user_id')->all());

            $overlapExists = LeaveRequest::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('employee_id', $employee->getKey())
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('start_date', '<=', $input['end_date'])
                ->whereDate('end_date', '>=', $input['start_date'])
                ->lockForUpdate()
                ->exists();

            if ($overlapExists) {
                throw new LeaveManagementException(
                    'LEAVE_REQUEST_OVERLAP',
                    409,
                    'The requested dates overlap a pending or approved leave request.',
                );
            }

            $now = Carbon::now('UTC');
            $snapshot = $workflow->map(static fn (LeaveApprovalWorkflowStep $step): array => [
                'step_order' => (int) $step->step_order,
                'approver_user_id' => (int) $step->approver_user_id,
            ])->values()->all();

            $leaveRequest = LeaveRequest::query()->create([
                'tenant_id' => $tenant->getKey(),
                'employee_id' => $employee->getKey(),
                'leave_type_id' => $leaveType->getKey(),
                'requested_by_user_id' => $user->getKey(),
                'start_date' => $input['start_date'],
                'end_date' => $input['end_date'],
                'reason' => trim($input['reason']),
                'status' => 'pending',
                'workflow_snapshot' => ['steps' => $snapshot],
                'submitted_at' => $now,
            ]);
            $this->leaveBalances->reserve($tenant, $leaveRequest, $leaveType);

            foreach ($snapshot as $step) {
                LeaveRequestApprovalStep::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'leave_request_id' => $leaveRequest->getKey(),
                    'step_order' => $step['step_order'],
                    'approver_user_id' => $step['approver_user_id'],
                    'status' => 'pending',
                ]);
            }

            $this->recordEvent($tenant, $leaveRequest, $user, 'submitted', [
                'leave_type_id' => $leaveType->getKey(),
                'start_date' => $input['start_date'],
                'end_date' => $input['end_date'],
                'approval_step_count' => count($snapshot),
            ]);
            $this->notifications->forOwner(
                $tenant, $employee->id, $snapshot[0]['approver_user_id'], 'leave_approval_needed',
                $leaveRequest->id, ['step_order' => $snapshot[0]['step_order']],
            );

            return $this->requestQuery($tenant)
                ->whereKey($leaveRequest->getKey())
                ->firstOrFail();
        }, attempts: 3);
    }

    public function cancel(
        User $authenticatedUser,
        Tenant $tenant,
        string $leaveRequestId,
    ): LeaveRequest {
        return DB::transaction(function () use ($authenticatedUser, $tenant, $leaveRequestId): LeaveRequest {
            [$user, $employee] = $this->lockEmployeePrincipal($authenticatedUser, $tenant);
            $leaveRequest = LeaveRequest::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('employee_id', $employee->getKey())
                ->whereKey($leaveRequestId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($leaveRequest->status !== 'pending') {
                throw new LeaveManagementException(
                    'LEAVE_REQUEST_NOT_PENDING',
                    409,
                    'Only pending leave requests can be cancelled.',
                );
            }

            $leaveRequest->forceFill([
                'status' => 'cancelled',
                'completed_at' => Carbon::now('UTC'),
            ])->save();
            $leaveRequest->approvalSteps()
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'updated_at' => now()]);

            $this->leaveBalances->settle($tenant, $leaveRequest, false);
            $this->recordEvent($tenant, $leaveRequest, $user, 'cancelled');

            return $this->requestQuery($tenant)
                ->whereKey($leaveRequest->getKey())
                ->firstOrFail();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function decide(
        User $actor,
        Tenant $tenant,
        string $leaveRequestId,
        array $input,
    ): LeaveRequest {
        return DB::transaction(function () use ($actor, $tenant, $leaveRequestId, $input): LeaveRequest {
            $this->lockOwner($tenant, $actor);

            $leaveRequest = LeaveRequest::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($leaveRequestId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($leaveRequest->status !== 'pending') {
                throw new LeaveManagementException(
                    'LEAVE_REQUEST_NOT_PENDING',
                    409,
                    'Only pending leave requests can be decided.',
                );
            }

            $currentStep = LeaveRequestApprovalStep::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('leave_request_id', $leaveRequest->getKey())
                ->where('status', 'pending')
                ->orderBy('step_order')
                ->lockForUpdate()
                ->first();

            if ($currentStep === null || (int) $currentStep->approver_user_id !== (int) $actor->getKey()) {
                throw new LeaveManagementException(
                    'NOT_CURRENT_APPROVER',
                    403,
                    'The authenticated owner is not the current approver for this request.',
                );
            }

            $decision = $input['decision'];
            $decisionReason = $decision === 'reject' ? trim((string) $input['reason']) : null;
            $now = Carbon::now('UTC');

            $currentStep->forceFill([
                'status' => $decision === 'approve' ? 'approved' : 'rejected',
                'decision_reason' => $decisionReason,
                'decided_at' => $now,
            ])->save();

            $hasRemainingSteps = LeaveRequestApprovalStep::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('leave_request_id', $leaveRequest->getKey())
                ->where('status', 'pending')
                ->exists();

            $requestStatus = match (true) {
                $decision === 'reject' => 'rejected',
                ! $hasRemainingSteps => 'approved',
                default => 'pending',
            };

            if ($requestStatus !== 'pending') {
                $leaveRequest->forceFill([
                    'status' => $requestStatus,
                    'completed_at' => $now,
                ])->save();

                if ($requestStatus === 'rejected') {
                    $leaveRequest->approvalSteps()
                        ->where('status', 'pending')
                        ->update(['status' => 'cancelled', 'updated_at' => $now]);
                }
                $this->leaveBalances->settle($tenant, $leaveRequest, $requestStatus === 'approved');
            }

            $this->recordEvent($tenant, $leaveRequest, $actor, $decision === 'approve' ? 'approved_step' : 'rejected', [
                'step_order' => (int) $currentStep->step_order,
                'reason' => $decisionReason,
                'request_status' => $requestStatus,
            ]);
            if ($requestStatus === 'pending') {
                $nextStep = LeaveRequestApprovalStep::query()->where('tenant_id', $tenant->id)
                    ->where('leave_request_id', $leaveRequest->id)->where('status', 'pending')
                    ->orderBy('step_order')->firstOrFail();
                $this->notifications->forOwner(
                    $tenant, $leaveRequest->employee_id, (int) $nextStep->approver_user_id, 'leave_approval_needed',
                    $leaveRequest->id, ['step_order' => (int) $nextStep->step_order],
                );
            } else {
                $this->notifications->forEmployee(
                    $tenant, $leaveRequest->employee_id, 'leave_decided', $leaveRequest->id, ['status' => $requestStatus],
                );
            }

            return $this->requestQuery($tenant)
                ->whereKey($leaveRequest->getKey())
                ->firstOrFail();
        });
    }

    public function reassignApprover(
        User $actor,
        Tenant $tenant,
        string $leaveRequestId,
        int $stepOrder,
        int $expectedApproverUserId,
        int $newApproverUserId,
    ): LeaveRequest {
        return DB::transaction(function () use (
            $actor,
            $tenant,
            $leaveRequestId,
            $stepOrder,
            $expectedApproverUserId,
            $newApproverUserId,
        ): LeaveRequest {
            $ids = array_unique([(int) $actor->getKey(), $newApproverUserId]);
            sort($ids, SORT_NUMERIC);
            $users = User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $memberships = DB::table('tenant_memberships')
                ->where('tenant_id', $tenant->getKey())
                ->whereIn('user_id', $ids)
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            foreach ($ids as $id) {
                $user = $users->get($id);
                $membership = $memberships->get($id);
                if ($user === null || ! $user->isActive() || $user->email_verified_at === null
                    || $membership === null || $membership->status !== 'active' || $membership->role !== 'owner') {
                    if ($id === (int) $actor->getKey()) {
                        throw new LeaveManagementException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
                    }

                    throw new LeaveManagementException(
                        'INVALID_APPROVER',
                        422,
                        'The replacement must be an active, verified owner in this tenant.',
                    );
                }
            }

            $leaveRequest = LeaveRequest::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($leaveRequestId)
                ->lockForUpdate()
                ->firstOrFail();
            if ($leaveRequest->status !== 'pending') {
                throw new LeaveManagementException('LEAVE_REQUEST_NOT_PENDING', 409, 'Only pending leave requests can be reassigned.');
            }

            $step = LeaveRequestApprovalStep::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('leave_request_id', $leaveRequest->getKey())
                ->where('step_order', $stepOrder)
                ->lockForUpdate()
                ->firstOrFail();
            if ($step->status !== 'pending') {
                throw new LeaveManagementException('APPROVAL_STEP_NOT_PENDING', 409, 'Only pending approval steps can be reassigned.');
            }
            if ((int) $step->approver_user_id !== $expectedApproverUserId) {
                throw new LeaveManagementException('APPROVER_CHANGED', 409, 'The approval step has changed; reload it before retrying.');
            }
            if ($expectedApproverUserId === $newApproverUserId) {
                throw new LeaveManagementException('INVALID_APPROVER', 422, 'The replacement must differ from the current approver.');
            }

            $step->forceFill(['approver_user_id' => $newApproverUserId])->save();
            $this->recordEvent($tenant, $leaveRequest, $actor, 'approver_reassigned', [
                'step_order' => $stepOrder,
                'previous_approver_user_id' => $expectedApproverUserId,
                'new_approver_user_id' => $newApproverUserId,
            ]);
            $currentStep = LeaveRequestApprovalStep::query()->where('tenant_id', $tenant->id)
                ->where('leave_request_id', $leaveRequest->id)->where('status', 'pending')
                ->orderBy('step_order')->firstOrFail();
            if ($currentStep->id === $step->id) {
                $this->notifications->forOwner(
                    $tenant, $leaveRequest->employee_id, $newApproverUserId, 'leave_approval_needed',
                    $leaveRequest->id, ['step_order' => $stepOrder],
                );
            }

            return $this->requestQuery($tenant)->whereKey($leaveRequest->getKey())->firstOrFail();
        }, attempts: 3);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function lockEmployeePrincipal(User $authenticatedUser, Tenant $tenant): array
    {
        $user = User::query()->whereKey($authenticatedUser->getKey())->lockForUpdate()->first();
        if ($user === null || ! $user->isActive() || $user->email_verified_at === null) {
            throw new LeaveManagementException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
        }

        $candidateLink = EmployeeUserLink::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->first();

        if ($candidateLink === null) {
            throw new LeaveManagementException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        $employee = Employee::withTrashed()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($candidateLink->employee_id)
            ->lockForUpdate()
            ->first();
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('role', 'employee')
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();
        $link = EmployeeUserLink::query()
            ->whereKey($candidateLink->getKey())
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('employee_id', $candidateLink->employee_id)
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->lockForUpdate()
            ->first();

        if ($employee === null || $membership === null || $link === null) {
            throw new LeaveManagementException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        if ($employee->trashed() || $employee->status !== 'active') {
            throw new LeaveManagementException('EMPLOYEE_NOT_ACTIVE', 403, 'The employee is not active.');
        }

        return [$user, $employee];
    }

    /**
     * @return array{0: Employee, 1: EmployeeUserLink}
     */
    private function readEmployee(User $user, Tenant $tenant): array
    {
        if (! $user->isActive() || $user->email_verified_at === null) {
            throw new LeaveManagementException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
        }

        $link = $this->employeeUserLinks->currentForUser($tenant, $user);
        $employee = $link === null
            ? null
            : Employee::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereKey($link->employee_id)
                ->where('status', 'active')
                ->first();

        if ($link === null || $employee === null) {
            throw new LeaveManagementException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        return [$employee, $link];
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
     * @param  list<int|string>  $approverUserIds
     */
    private function assertWorkflowApproversActive(Tenant $tenant, array $approverUserIds): void
    {
        $activeApprovers = DB::table('tenant_memberships')
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->where('tenant_memberships.tenant_id', $tenant->getKey())
            ->where('tenant_memberships.role', 'owner')
            ->where('tenant_memberships.status', 'active')
            ->where('users.account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->whereNotNull('users.email_verified_at')
            ->whereIn('tenant_memberships.user_id', $approverUserIds)
            ->lockForUpdate()
            ->pluck('tenant_memberships.user_id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();

        if (count($activeApprovers) !== count($approverUserIds)) {
            throw new LeaveManagementException(
                'APPROVER_NOT_ACTIVE',
                409,
                'The configured approval workflow contains an inactive approver.',
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function recordEvent(
        Tenant $tenant,
        LeaveRequest $leaveRequest,
        User $actor,
        string $eventType,
        ?array $payload = null,
    ): void {
        LeaveRequestEvent::query()->create([
            'tenant_id' => $tenant->getKey(),
            'leave_request_id' => $leaveRequest->getKey(),
            'actor_user_id' => $actor->getKey(),
            'event_type' => $eventType,
            'payload' => $payload,
            'created_at' => Carbon::now('UTC'),
        ]);
    }

    private function requestQuery(Tenant $tenant): Builder
    {
        return LeaveRequest::query()
            ->where('tenant_id', $tenant->getKey())
            ->with(['leaveType', 'approvalSteps']);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function perPage(array $query): int
    {
        return min(max((int) ($query['per_page'] ?? 15), 1), 100);
    }
}
