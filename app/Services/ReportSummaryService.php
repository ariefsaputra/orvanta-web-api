<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Payslip;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

class ReportSummaryService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /** @return array{active_employees: int, present_today: int, attendance_percentage: float, active_leave: int, pending_overtime: int} */
    public function dashboard(User $user): array
    {
        $summary = [
            'active_employees' => 0,
            'present_today' => 0,
            'attendance_percentage' => 0.0,
            'active_leave' => 0,
            'pending_overtime' => 0,
        ];
        $today = today()->toDateString();

        foreach ($user->activeTenants()->wherePivotIn('role', ['owner', 'hr'])->get() as $tenant) {
            $this->tenantContext->set($tenant);
            Gate::forUser($user)->authorize('view-report-summary');

            $summary['active_employees'] += Employee::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->count();
            $summary['present_today'] += AttendanceRecord::query()
                ->where('tenant_id', $tenant->id)
                ->whereDate('work_date', $today)
                ->whereNotNull('clocked_in_at')
                ->count();
            $summary['active_leave'] += LeaveRequest::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', $today)
                ->whereDate('end_date', '>=', $today)
                ->distinct('employee_id')
                ->count('employee_id');
            $summary['pending_overtime'] += OvertimeRequest::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'pending')
                ->count();
        }

        if ($summary['active_employees'] > 0) {
            $summary['attendance_percentage'] = round(($summary['present_today'] / $summary['active_employees']) * 100, 1);
        }

        return $summary;
    }

    /** @return array{active: int} */
    public function activeEmployees(User $user): array
    {
        Gate::forUser($user)->authorize('view-report-summary');

        return ['active' => Employee::query()
            ->where('tenant_id', $this->tenantContext->current()->id)
            ->where('status', 'active')->count()];
    }

    /** @return array<string, mixed> */
    public function attendance(User $user, string $from, string $to): array
    {
        Gate::forUser($user)->authorize('view-report-summary');
        $query = AttendanceRecord::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->whereNotNull('clocked_in_at')->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to);
        $totals = $query->selectRaw(
            "COUNT(*) AS records, SUM(CASE WHEN status = 'clocked_in' THEN 1 ELSE 0 END) AS clocked_in, "
            ."SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed, "
            ."SUM(CASE WHEN arrival_status = 'late' THEN 1 ELSE 0 END) AS late, SUM(worked_minutes) AS worked_minutes",
        )->firstOrFail();

        return [
            'from' => $from, 'to' => $to, 'records' => (int) $totals->records,
            'clocked_in' => (int) $totals->clocked_in, 'completed' => (int) $totals->completed,
            'late' => (int) $totals->late, 'worked_minutes' => (int) $totals->worked_minutes,
        ];
    }

    /** @return array<string, mixed> */
    public function leave(User $user, string $from, string $to): array
    {
        Gate::forUser($user)->authorize('view-report-summary');
        $groups = LeaveRequest::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->whereDate('start_date', '>=', $from)->whereDate('start_date', '<=', $to)
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $counts = [];
        foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status) {
            $counts[$status] = (int) ($groups[$status] ?? 0);
        }

        return ['from' => $from, 'to' => $to, 'total' => array_sum($counts), 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    public function payslips(User $user, string $month): array
    {
        Gate::forUser($user)->authorize('view-report-summary');
        $period = Carbon::createFromFormat('!Y-m', $month, 'UTC')->toDateString();
        $count = Payslip::query()->where('tenant_id', $this->tenantContext->current()->id)
            ->whereDate('period', $period)->where('status', 'published')->count();

        return ['month' => $month, 'published' => $count];
    }
}
