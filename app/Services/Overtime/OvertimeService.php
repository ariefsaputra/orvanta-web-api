<?php

namespace App\Services\Overtime;

use App\Exceptions\OvertimeException;
use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\OvertimeApprovalStep;
use App\Models\OvertimeRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OvertimeService
{
    public function __construct(private readonly EmployeeUserLinkService $links) {}

    public function workflow(Tenant $tenant): Collection
    {
        return DB::table('overtime_workflow_steps')->where('tenant_id', $tenant->getKey())
            ->orderBy('step_order')->get(['step_order', 'approver_user_id']);
    }

    /** @param list<int> $approverIds */
    public function replaceWorkflow(Tenant $tenant, User $actor, array $approverIds): Collection
    {
        return DB::transaction(function () use ($tenant, $actor, $approverIds): Collection {
            $this->lockOwner($tenant, $actor);
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $this->assertApproversActive($tenant, $approverIds);
            DB::table('overtime_workflow_steps')->where('tenant_id', $tenant->getKey())->delete();
            foreach ($approverIds as $index => $id) {
                DB::table('overtime_workflow_steps')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->getKey(),
                    'step_order' => $index + 1, 'approver_user_id' => $id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->event($tenant, null, $actor, 'workflow_replaced', ['approver_user_ids' => $approverIds]);

            return $this->workflow($tenant);
        }, attempts: 3);
    }

    /** @param array<string, mixed> $query */
    public function ownerRequests(Tenant $tenant, array $query): LengthAwarePaginator
    {
        return $this->query($tenant)->with(['employee' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('submitted_at')->paginate($this->perPage($query));
    }

    /** @param array<string, mixed> $query */
    public function employeeRequests(Tenant $tenant, User $user, array $query): LengthAwarePaginator
    {
        $employee = $this->employeeForRead($tenant, $user);

        return $this->query($tenant)->where('employee_id', $employee->getKey())
            ->orderByDesc('submitted_at')->paginate($this->perPage($query));
    }

    public function ownerRequest(Tenant $tenant, string $id): OvertimeRequest
    {
        return $this->query($tenant)->with(['employee' => fn ($query) => $query->withTrashed()])
            ->whereKey($id)->firstOrFail();
    }

    public function employeeRequest(Tenant $tenant, User $user, string $id): OvertimeRequest
    {
        return $this->query($tenant)->where('employee_id', $this->employeeForRead($tenant, $user)->getKey())
            ->whereKey($id)->firstOrFail();
    }

    /** @param array<string, mixed> $input */
    public function create(Tenant $tenant, User $actor, array $input, bool $ownerAssignment): OvertimeRequest
    {
        return DB::transaction(function () use ($tenant, $actor, $input, $ownerAssignment): OvertimeRequest {
            if ($ownerAssignment) {
                $this->lockOwner($tenant, $actor);
                $employee = Employee::query()->where('tenant_id', $tenant->getKey())->whereKey($input['employee_id'])
                    ->where('status', 'active')->lockForUpdate()->firstOrFail();
            } else {
                $employee = $this->lockEmployee($tenant, $actor);
            }
            $workflow = DB::table('overtime_workflow_steps')->where('tenant_id', $tenant->getKey())
                ->orderBy('step_order')->lockForUpdate()->get(['step_order', 'approver_user_id']);
            if ($workflow->isEmpty()) {
                throw new OvertimeException('OVERTIME_WORKFLOW_NOT_CONFIGURED', 409, 'An overtime approval workflow is required.');
            }
            $this->assertApproversActive($tenant, $workflow->pluck('approver_user_id')->all());
            $start = Carbon::parse($input['planned_start_at'])->utc();
            $end = Carbon::parse($input['planned_end_at'])->utc();
            if (OvertimeRequest::query()->where('tenant_id', $tenant->getKey())->where('employee_id', $employee->getKey())
                ->whereIn('status', ['pending', 'approved'])->where('planned_start_at', '<', $end)
                ->where('planned_end_at', '>', $start)->lockForUpdate()->exists()) {
                throw new OvertimeException('OVERTIME_OVERLAP', 409, 'The planned interval overlaps an existing overtime request.');
            }
            $snapshot = $workflow->map(fn (object $step): array => [
                'step_order' => (int) $step->step_order, 'approver_user_id' => (int) $step->approver_user_id,
            ])->all();
            $overtime = OvertimeRequest::query()->create([
                'tenant_id' => $tenant->getKey(), 'employee_id' => $employee->getKey(),
                'created_by_user_id' => $actor->getKey(), 'source' => $ownerAssignment ? 'owner' : 'employee',
                'planned_start_at' => $start, 'planned_end_at' => $end, 'reason' => trim($input['reason']),
                'status' => 'pending', 'workflow_snapshot' => ['steps' => $snapshot], 'submitted_at' => now(),
            ]);
            foreach ($snapshot as $step) {
                OvertimeApprovalStep::query()->create([
                    'tenant_id' => $tenant->getKey(), 'overtime_request_id' => $overtime->getKey(),
                    'step_order' => $step['step_order'], 'approver_user_id' => $step['approver_user_id'], 'status' => 'pending',
                ]);
            }
            $this->event($tenant, $overtime, $actor, 'submitted', ['source' => $overtime->source]);

            return $this->ownerRequest($tenant, $overtime->getKey());
        }, attempts: 3);
    }

    public function cancel(Tenant $tenant, User $actor, string $id, bool $ownerAssignment): OvertimeRequest
    {
        return DB::transaction(function () use ($tenant, $actor, $id, $ownerAssignment): OvertimeRequest {
            if ($ownerAssignment) {
                $this->lockOwner($tenant, $actor);
                $employee = null;
            } else {
                $employee = $this->lockEmployee($tenant, $actor);
            }
            $query = OvertimeRequest::query()->where('tenant_id', $tenant->getKey())->whereKey($id)
                ->where('source', $ownerAssignment ? 'owner' : 'employee')->where('created_by_user_id', $actor->getKey());
            if ($employee !== null) {
                $query->where('employee_id', $employee->getKey());
            }
            $overtime = $query->lockForUpdate()->firstOrFail();
            if ($overtime->status !== 'pending') {
                throw new OvertimeException('OVERTIME_NOT_PENDING', 409, 'Only pending overtime requests can be cancelled.');
            }
            $overtime->update(['status' => 'cancelled', 'completed_at' => now()]);
            $overtime->approvalSteps()->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->event($tenant, $overtime, $actor, 'cancelled');

            return $this->ownerRequest($tenant, $id);
        }, attempts: 3);
    }

    /** @param array<string, mixed> $input */
    public function decide(Tenant $tenant, User $actor, string $id, array $input): OvertimeRequest
    {
        return DB::transaction(function () use ($tenant, $actor, $id, $input): OvertimeRequest {
            $this->lockOwner($tenant, $actor);
            $overtime = OvertimeRequest::query()->where('tenant_id', $tenant->getKey())->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($overtime->status !== 'pending') {
                throw new OvertimeException('OVERTIME_NOT_PENDING', 409, 'Only pending overtime requests can be decided.');
            }
            $step = $overtime->approvalSteps()->where('status', 'pending')->lockForUpdate()->first();
            if ($step === null || (int) $step->approver_user_id !== (int) $actor->getKey()) {
                throw new OvertimeException('NOT_CURRENT_APPROVER', 403, 'The authenticated owner is not the current approver.');
            }
            $approved = $input['decision'] === 'approve';
            $step->update([
                'status' => $approved ? 'approved' : 'rejected',
                'decision_reason' => $approved ? null : trim($input['reason']), 'decided_at' => now(),
            ]);
            $remaining = $overtime->approvalSteps()->where('status', 'pending')->exists();
            if (! $approved || ! $remaining) {
                $overtime->update(['status' => $approved ? 'approved' : 'rejected', 'completed_at' => now()]);
                if (! $approved) {
                    $overtime->approvalSteps()->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
            }
            $this->event($tenant, $overtime, $actor, $approved ? 'approved_step' : 'rejected', [
                'step_order' => $step->step_order, 'reason' => $step->decision_reason, 'request_status' => $overtime->status,
            ]);

            return $this->ownerRequest($tenant, $id);
        }, attempts: 3);
    }

    private function lockOwner(Tenant $tenant, User $actor): void
    {
        $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        $membership = DB::table('tenant_memberships')->where('tenant_id', $tenant->getKey())
            ->where('user_id', $actor->getKey())->where('role', 'owner')->where('status', 'active')->lockForUpdate()->first();
        if ($user === null || ! $user->isActive() || $user->email_verified_at === null || $membership === null) {
            throw new OvertimeException('FORBIDDEN', 403, 'The authenticated owner is not eligible.');
        }
    }

    private function lockEmployee(Tenant $tenant, User $actor): Employee
    {
        $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        if ($user === null || ! $user->isActive() || $user->email_verified_at === null) {
            throw new OvertimeException('FORBIDDEN', 403, 'The authenticated employee is not eligible.');
        }
        $link = $this->links->activeForUser($tenant, $user);
        $employee = $link === null ? null : Employee::query()->where('tenant_id', $tenant->getKey())
            ->whereKey($link->employee_id)->lockForUpdate()->first();
        $membership = DB::table('tenant_memberships')->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())->where('role', 'employee')->where('status', 'active')->lockForUpdate()->first();
        $link = $link === null || $employee === null ? null : EmployeeUserLink::query()->where('tenant_id', $tenant->getKey())
            ->whereKey($link->getKey())->where('user_id', $user->getKey())->where('employee_id', $employee->getKey())
            ->whereNull('revoked_at')->whereNull('effective_to')->lockForUpdate()->first();
        if ($employee === null || $employee->status !== 'active' || $membership === null || $link === null) {
            throw new OvertimeException('EMPLOYEE_NOT_LINKED', 404, 'An active employee link is required.');
        }

        return $employee;
    }

    private function employeeForRead(Tenant $tenant, User $user): Employee
    {
        $link = $this->links->currentForUser($tenant, $user);
        $employee = $link === null ? null : Employee::query()->where('tenant_id', $tenant->getKey())
            ->whereKey($link->employee_id)->where('status', 'active')->first();
        if ($employee === null) {
            throw new OvertimeException('EMPLOYEE_NOT_LINKED', 404, 'An active employee link is required.');
        }

        return $employee;
    }

    /** @param list<int|string> $ids */
    private function assertApproversActive(Tenant $tenant, array $ids): void
    {
        $count = DB::table('tenant_memberships')->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->where('tenant_memberships.tenant_id', $tenant->getKey())->where('tenant_memberships.role', 'owner')
            ->where('tenant_memberships.status', 'active')->where('users.account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->whereNotNull('users.email_verified_at')->whereIn('tenant_memberships.user_id', $ids)
            ->lockForUpdate()->get(['tenant_memberships.user_id'])->count();
        if ($count !== count($ids)) {
            throw new OvertimeException('INVALID_APPROVER', 422, 'Every approver must be an active verified owner in this tenant.');
        }
    }

    /** @param array<string, mixed>|null $payload */
    private function event(Tenant $tenant, ?OvertimeRequest $overtime, User $actor, string $type, ?array $payload = null): void
    {
        DB::table('overtime_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->getKey(), 'overtime_request_id' => $overtime?->getKey(),
            'actor_user_id' => $actor->getKey(), 'event_type' => $type,
            'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    private function query(Tenant $tenant): Builder
    {
        return OvertimeRequest::query()->where('tenant_id', $tenant->getKey())->with('approvalSteps');
    }

    /** @param array<string, mixed> $query */
    private function perPage(array $query): int
    {
        return min(max((int) ($query['per_page'] ?? 15), 1), 100);
    }
}
