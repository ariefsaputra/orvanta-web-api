<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_read_only_approved_summaries_in_active_tenant(): void
    {
        [$tenant, $owner, $employee, $employeeUser] = $this->fixture();
        [$otherTenant] = $this->fixture();
        $hr = User::factory()->create(['email_verified_at' => now()]);
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee->update(['status' => 'active']);
        Employee::factory()->forTenant($tenant)->create(['status' => 'inactive']);
        Employee::factory()->forTenant($otherTenant)->create(['status' => 'active']);

        foreach ([$owner, $hr] as $user) {
            $this->asUser($user, $tenant)->getJson('/api/v1/reports/employees/active')
                ->assertOk()->assertExactJson(['data' => ['active' => 1]])
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->asUser($user, $tenant)->getJson('/api/v1/reports/attendance/daily?date=2026-01-01')
                ->assertOk()->assertJsonPath('data.records', 0);
            $this->asUser($user, $tenant)->getJson('/api/v1/reports/attendance/monthly?month=2026-01')
                ->assertOk()->assertJsonPath('data.records', 0);
            $this->asUser($user, $tenant)->getJson('/api/v1/reports/leave?from=2026-01-01&to=2026-01-31')
                ->assertOk()->assertJsonPath('data.counts.pending', 0);
            $this->asUser($user, $tenant)->getJson('/api/v1/reports/payslips?month=2026-01')
                ->assertOk()->assertJsonPath('data.published', 0);
        }

        $this->asUser($hr, $tenant)->getJson('/api/v1/employees')->assertOk();
        $this->asUser($hr, $tenant)->getJson('/api/v1/attendance/records')->assertForbidden();
        $this->asUser($hr, $tenant)->getJson('/api/v1/leave/requests')->assertForbidden();
        $this->asUser($hr, $tenant)->getJson('/api/v1/payroll/payslips')->assertForbidden();
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/employees/active')->assertForbidden();
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/leave?from=2026-01-01&to=2026-01-31')->assertForbidden();
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/attendance/daily')->assertForbidden();
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/attendance/monthly?month=2026-01')->assertForbidden();
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/payslips?month=2026-01')->assertForbidden();
        $this->asUser($hr, $otherTenant)->getJson('/api/v1/reports/employees/active')->assertNotFound();
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->asUser($hr, $tenant)->getJson('/api/v1/reports/employees/active')->assertNotFound();
    }

    public function test_leave_and_payslip_reports_are_count_only_and_tenant_scoped(): void
    {
        [$tenant, $owner, $employee, $employeeUser] = $this->fixture();
        [$otherTenant, $otherOwner, $otherEmployee] = $this->fixture();
        $type = LeaveType::factory()->forTenant($tenant)->create();
        $otherType = LeaveType::factory()->forTenant($otherTenant)->create();
        foreach ([
            [$tenant, $employee, $employeeUser, $type, '2026-01-01', 'pending'],
            [$tenant, $employee, $employeeUser, $type, '2026-01-02', 'approved'],
            [$tenant, $employee, $employeeUser, $type, '2025-12-31', 'rejected'],
            [$otherTenant, $otherEmployee, $otherOwner, $otherType, '2026-01-01', 'approved'],
        ] as [$recordTenant, $recordEmployee, $requester, $recordType, $date, $status]) {
            LeaveRequest::query()->create([
                'tenant_id' => $recordTenant->id, 'employee_id' => $recordEmployee->id, 'leave_type_id' => $recordType->id,
                'requested_by_user_id' => $requester->id, 'start_date' => $date, 'end_date' => $date,
                'reason' => 'Private', 'status' => $status, 'workflow_snapshot' => ['steps' => []], 'submitted_at' => now(),
            ]);
        }
        Payslip::factory()->forEmployee($employee, $owner)->create(['period' => '2026-01-01', 'status' => 'published']);
        Payslip::factory()->forEmployee($employee, $owner)->create(['period' => '2026-02-01', 'status' => 'draft']);
        Payslip::factory()->forEmployee($otherEmployee, $otherOwner)->create(['period' => '2026-01-01', 'status' => 'published']);
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/leave?from=2026-01-01&to=2026-01-31')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
                'from' => '2026-01-01', 'to' => '2026-01-31', 'total' => 2,
                'counts' => ['pending' => 1, 'approved' => 1, 'rejected' => 0, 'cancelled' => 0],
            ]]);
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/payslips?month=2026-01')
            ->assertOk()->assertExactJson(['data' => ['month' => '2026-01', 'published' => 1]]);
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/payslips?month=2026-02')
            ->assertOk()->assertJsonPath('data.published', 0);
        $this->asUser($employeeUser, $tenant)->getJson('/api/v1/reports/payslips?month=2026-01')->assertForbidden();
    }

    public function test_dashboard_summary_is_tenant_scoped_and_real(): void
    {
        [$tenant, $owner, $employee] = $this->fixture();
        [$otherTenant, $otherOwner, $otherEmployee] = $this->fixture();
        Employee::factory()->forTenant($tenant)->create(['status' => 'inactive']);
        $type = LeaveType::factory()->forTenant($tenant)->create();
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'requested_by_user_id' => $owner->id, 'start_date' => today()->toDateString(), 'end_date' => today()->toDateString(),
            'reason' => 'Personal', 'status' => 'approved', 'workflow_snapshot' => ['steps' => []], 'submitted_at' => now(),
        ]);
        OvertimeRequest::factory()->forEmployee($employee, $owner)->create();
        OvertimeRequest::factory()->forEmployee($otherEmployee, $otherOwner)->create();

        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/dashboard')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.active_employees', 1)
            ->assertJsonPath('data.present_today', 0)
            ->assertJsonPath('data.active_leave', 1)
            ->assertJsonPath('data.pending_overtime', 1);
    }

    public function test_reports_validate_dates_and_tenant_input(): void
    {
        [$tenant, $owner] = $this->fixture();
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/attendance/daily?date=2026-02-30')
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/attendance/monthly?month=0000-01')
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/leave?from=2024-01-01&to=2025-01-01')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->asUser($owner, $tenant)->getJson('/api/v1/reports/payslips?month=2026-01&tenant_id='.$tenant->id)
            ->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
    }

    /** @return array{Tenant, User, Employee, User} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);

        return [$tenant, $owner, Employee::factory()->forTenant($tenant)->create(), $user];
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }
}
