<?php

namespace App\Services\Leave;

use App\Exceptions\LeaveManagementException;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\EmployeeUserLinkService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class LeaveBalanceService
{
    public function __construct(private readonly EmployeeUserLinkService $employeeLinks) {}

    public function employeeBalances(Tenant $tenant, User $user): LengthAwarePaginator
    {
        $link = $this->employeeLinks->currentForUser($tenant, $user);
        $employee = $link === null ? null : Employee::query()
            ->where('tenant_id', $tenant->getKey())->whereKey($link->employee_id)->where('status', 'active')->first();
        if ($employee === null) {
            throw new LeaveManagementException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        return $this->balances($tenant, $employee->getKey());
    }

    public function ownerBalances(Tenant $tenant, string $employeeId): LengthAwarePaginator
    {
        Employee::query()->where('tenant_id', $tenant->getKey())->whereKey($employeeId)->firstOrFail();

        return $this->balances($tenant, $employeeId);
    }

    public function allocate(Tenant $tenant, User $actor, string $employeeId, string $leaveTypeId, int $year, int $days): LeaveBalance
    {
        return DB::transaction(function () use ($tenant, $actor, $employeeId, $leaveTypeId, $year, $days): LeaveBalance {
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            $membership = DB::table('tenant_memberships')->where('tenant_id', $tenant->getKey())
                ->where('user_id', $actor->getKey())->where('role', 'owner')->where('status', 'active')
                ->lockForUpdate()->first();
            if ($user === null || ! $user->isActive() || $user->email_verified_at === null || $membership === null) {
                throw new LeaveManagementException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
            }
            Employee::query()->where('tenant_id', $tenant->getKey())->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $type = LeaveType::query()->where('tenant_id', $tenant->getKey())->whereKey($leaveTypeId)->lockForUpdate()->firstOrFail();
            if (! $type->tracks_balance) {
                throw new LeaveManagementException('LEAVE_BALANCE_NOT_ENABLED', 409, 'Balance tracking is not enabled for this leave type.');
            }
            $balance = LeaveBalance::query()->where('tenant_id', $tenant->getKey())->where('employee_id', $employeeId)
                ->where('leave_type_id', $leaveTypeId)->where('year', $year)->lockForUpdate()->first();
            $previous = $balance?->allocated_days ?? 0;
            if ($balance !== null && $days < $balance->reserved_days + $balance->used_days) {
                throw new LeaveManagementException('LEAVE_BALANCE_BELOW_COMMITTED', 409, 'Allocation cannot be lower than reserved and used days.');
            }
            if ($balance === null) {
                $balance = LeaveBalance::query()->create([
                    'tenant_id' => $tenant->getKey(), 'employee_id' => $employeeId,
                    'leave_type_id' => $leaveTypeId, 'year' => $year, 'allocated_days' => $days,
                ]);
            } elseif ($previous !== $days) {
                $balance->update(['allocated_days' => $days]);
            } else {
                return $balance;
            }
            DB::table('leave_balance_events')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->getKey(),
                'leave_balance_id' => $balance->getKey(), 'actor_user_id' => $actor->getKey(),
                'previous_allocation' => $previous, 'new_allocation' => $days, 'created_at' => now(),
            ]);

            return $balance->refresh();
        }, attempts: 3);
    }

    public function reserve(Tenant $tenant, LeaveRequest $request, LeaveType $type): void
    {
        if (! $type->tracks_balance) {
            return;
        }
        $start = Carbon::parse($request->start_date)->startOfDay();
        $end = Carbon::parse($request->end_date)->startOfDay();
        if ($start->year !== $end->year) {
            throw new LeaveManagementException('LEAVE_BALANCE_CROSS_YEAR', 422, 'Balance-tracked leave cannot cross calendar years.');
        }
        $days = (int) $start->diffInDays($end) + 1;
        $balance = LeaveBalance::query()->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $request->employee_id)->where('leave_type_id', $type->getKey())
            ->where('year', $start->year)->lockForUpdate()->first();
        if ($balance === null || $balance->allocated_days - $balance->reserved_days - $balance->used_days < $days) {
            throw new LeaveManagementException('INSUFFICIENT_LEAVE_BALANCE', 409, 'There is not enough leave balance.');
        }
        $balance->increment('reserved_days', $days);
        DB::table('leave_balance_reservations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->getKey(),
            'leave_request_id' => $request->getKey(), 'leave_balance_id' => $balance->getKey(),
            'days' => $days, 'status' => 'reserved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function settle(Tenant $tenant, LeaveRequest $request, bool $approved): void
    {
        $reservation = DB::table('leave_balance_reservations')->where('tenant_id', $tenant->getKey())
            ->where('leave_request_id', $request->getKey())->lockForUpdate()->first();
        if ($reservation === null) {
            return;
        }
        $balance = LeaveBalance::query()->where('tenant_id', $tenant->getKey())
            ->whereKey($reservation->leave_balance_id)->lockForUpdate()->firstOrFail();
        if ($reservation->status !== 'reserved' || $balance->reserved_days < $reservation->days) {
            throw new LogicException('Leave balance reservation is inconsistent.');
        }
        $balance->reserved_days -= $reservation->days;
        if ($approved) {
            $balance->used_days += $reservation->days;
        }
        $balance->save();
        DB::table('leave_balance_reservations')->where('id', $reservation->id)->update([
            'status' => $approved ? 'used' : 'released', 'updated_at' => now(),
        ]);
    }

    private function balances(Tenant $tenant, string $employeeId): LengthAwarePaginator
    {
        return LeaveBalance::query()->where('tenant_id', $tenant->getKey())->where('employee_id', $employeeId)
            ->orderByDesc('year')->orderBy('leave_type_id')->paginate(15);
    }
}
