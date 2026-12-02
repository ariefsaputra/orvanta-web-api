<?php

namespace Tests\Feature;

use App\Models\AttendanceWorkSchedule;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmployeeUserLink;
use App\Models\PayrollWorkdayVersion;
use App\Models\Payslip;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class PayslipTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_list_tenant_payslips_without_management_access(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $hr = User::factory()->create();
        $hr->tenants()->attach($f['tenant']->id, ['role' => 'hr']);
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))
            ->assertCreated()->json('data.id');
        $this->asUser($foreign['owner'], $foreign['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($foreign['employee']))
            ->assertCreated();
        $this->asUser($hr, $f['tenant'])->getJson('/api/v1/payroll/payslips')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.net_amount', '1350.00');
        $this->asUser($f['employee_user'], $f['tenant'])->getJson('/api/v1/payroll/payslips')->assertForbidden();
        $this->asUser($hr, $foreign['tenant'])->getJson('/api/v1/payroll/payslips')->assertNotFound();
        $this->asUser($hr, $f['tenant'])->getJson('/api/v1/payroll/payslips/'.$id)->assertForbidden();
        $this->asUser($hr, $f['tenant'])->get('/api/v1/payroll/payslips/'.$id.'/pdf')->assertForbidden();
        $this->asUser($hr, $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertForbidden();
        $this->asUser($hr, $f['tenant'])->putJson('/api/v1/payroll/payslips/'.$id, $this->updatePayload(1))->assertForbidden();
        $this->asUser($hr, $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertForbidden();
        $hr->tenants()->updateExistingPivot($f['tenant']->id, ['status' => 'revoked']);
        $this->asUser($hr, $f['tenant'])->getJson('/api/v1/payroll/payslips')->assertNotFound();
    }

    public function test_owner_publishes_prorated_payslip_and_employee_can_download_private_pdf(): void
    {
        $f = $this->fixture();
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))
            ->assertCreated()->assertJsonPath('data.total_workdays', 23)->assertJsonPath('data.paid_workdays', 13)
            ->assertJsonPath('data.base_amount', '1300.00')->assertJsonPath('data.gross_amount', '1400.00')
            ->assertJsonPath('data.net_amount', '1350.00')->assertHeader('Cache-Control', 'no-store, private')->json('data.id');
        $this->asUser($f['employee_user'], $f['tenant'])->getJson('/api/v1/payroll/me/payslips/'.$id)->assertNotFound();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 2);
        $this->assertDatabaseHas('operational_notifications', [
            'tenant_id' => $f['tenant']->id, 'employee_id' => $f['employee']->id,
            'recipient_user_id' => $f['employee_user']->id, 'event_type' => 'payslip_published', 'subject_id' => $id,
            'email_status' => 'queued',
        ]);
        $this->asUser($f['employee_user'], $f['tenant'])->getJson('/api/v1/payroll/me/payslips')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.net_amount', '1350.00');
        $pdf = $this->asUser($f['employee_user'], $f['tenant'])->get('/api/v1/payroll/me/payslips/'.$id.'/pdf');
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertDatabaseHas('employee_change_events', ['employee_id' => $f['employee']->id, 'actor_user_id' => $f['employee_user']->id, 'event_type' => 'payslip_downloaded']);
        $this->asUser($f['owner'], $f['tenant'])->putJson('/api/v1/payroll/payslips/'.$id, $this->updatePayload(2))->assertStatus(409);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertStatus(409);
    }

    public function test_payslip_publication_records_missing_account_without_blocking_publication(): void
    {
        $f = $this->fixture();
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertCreated()->json('data.id');
        EmployeeUserLink::query()->where('employee_id', $f['employee']->id)->update([
            'revoked_at' => now(), 'effective_to' => now()->toDateString(),
        ]);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseHas('operational_notifications', [
            'employee_id' => $f['employee']->id, 'subject_id' => $id, 'recipient_user_id' => null,
            'email_status' => 'skipped', 'email_error_code' => 'recipient_unavailable',
        ]);
        $this->asUser($f['owner'], $f['tenant'])->getJson('/api/v1/notifications/delivery-issues')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject_id', $id);
    }

    public function test_source_change_and_stale_version_require_recalculation_and_review(): void
    {
        $f = $this->fixture();
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertCreated()->json('data.id');
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/employees/'.$f['employee']->id.'/salary-history', [
            'effective_date' => '2025-01-20', 'monthly_amount' => '4600.00',
        ])->assertCreated();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertStatus(409);
        $this->asUser($f['owner'], $f['tenant'])->putJson('/api/v1/payroll/payslips/'.$id, $this->updatePayload(1))
            ->assertOk()->assertJsonPath('data.base_amount', '2300.00')->assertJsonPath('data.version', 2);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertStatus(409);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 2])
            ->assertOk()->assertJsonPath('data.net_amount', '2350.00');
    }

    public function test_end_date_rounding_and_invalid_financial_inputs(): void
    {
        $f = $this->fixture();
        $body = $this->payload($f['employee']);
        $body['employment_end_date'] = '2025-01-24';
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)
            ->assertCreated()->assertJsonPath('data.paid_workdays', 8)->assertJsonPath('data.base_amount', '800.00');
        $g = $this->fixture();
        $body = $this->payload($g['employee']);
        $body['deductions'][0]['amount'] = '9999.00';
        $this->asUser($g['owner'], $g['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('deductions');
        $body['deductions'][0]['amount'] = '1e2';
        $this->asUser($g['owner'], $g['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('deductions.0.amount');
        $body = $this->payload($g['employee']);
        $body['period'] = now()->addYear()->format('Y-m');
        $this->asUser($g['owner'], $g['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('period');
        $body['period'] = '0000-01';
        $this->asUser($g['owner'], $g['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_missing_source_and_cross_tenant_access_are_rejected(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $body = $this->payload($f['employee']);
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertForbidden();
        $this->asUser($foreign['owner'], $foreign['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertNotFound();
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertCreated()->json('data.id');
        $this->asUser($foreign['owner'], $foreign['tenant'])->getJson('/api/v1/payroll/payslips/'.$id)->assertNotFound();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertOk();
        $this->asUser($foreign['employee_user'], $foreign['tenant'])->getJson('/api/v1/payroll/me/payslips/'.$id)->assertNotFound();
        $this->asUser($foreign['employee_user'], $foreign['tenant'])->get('/api/v1/payroll/me/payslips/'.$id.'/pdf')->assertNotFound();
        $other = $this->fixture();
        EmployeeSalary::query()->where('employee_id', $other['employee']->id)->delete();
        $this->asUser($other['owner'], $other['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($other['employee']))
            ->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_empty_components_and_half_up_rounding(): void
    {
        $f = $this->fixture();
        EmployeeSalary::query()->where('employee_id', $f['employee']->id)->update(['monthly_amount' => '11.50']);
        $body = $this->payload($f['employee']);
        $body['employment_end_date'] = '2025-01-15';
        $body['allowances'] = [];
        $body['deductions'] = [];
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)
            ->assertCreated()->assertJsonPath('data.total_workdays', 23)->assertJsonPath('data.paid_workdays', 1)
            ->assertJsonPath('data.base_amount', '1.00')->assertJsonPath('data.net_amount', '1.00');
    }

    public function test_company_timezone_controls_current_month_and_missing_timezone_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2025-01-31 18:00:00', 'UTC'));
        try {
            $f = $this->fixture();
            CompanyProfile::query()->where('tenant_id', $f['tenant']->id)->update(['timezone' => 'Asia/Jakarta']);
            $body = $this->payload($f['employee']);
            $body['period'] = '2025-02';
            $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertCreated();
            $body['period'] = '2025-03';
            $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('period');
            CompanyProfile::query()->where('tenant_id', $f['tenant']->id)->delete();
            $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))
                ->assertUnprocessable()->assertJsonValidationErrors('timezone');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_payslip_foreign_keys_and_guarded_migration(): void
    {
        $f = $this->fixture();
        $other = $this->fixture();
        foreach ([
            ['tenant_id' => $f['tenant']->id, 'employee_id' => $other['employee']->id, 'created_by_user_id' => $f['owner']->id],
            ['tenant_id' => $f['tenant']->id, 'employee_id' => $f['employee']->id, 'created_by_user_id' => $other['owner']->id],
        ] as $attributes) {
            try {
                Payslip::factory()->create($attributes);
                $this->fail('Cross-tenant reference must be rejected.');
            } catch (QueryException $exception) {
                $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
            }
        }
        $payslip = Payslip::factory()->forEmployee($f['employee'], $f['owner'])->create();
        $migration = require database_path('migrations/2026_11_15_001141_create_payslips_table.php');
        try {
            $migration->down();
            $this->fail('A nonempty payslip table must not be dropped.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot roll back payslips', $exception->getMessage());
        }
        $payslip->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('payslips'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('payslips'));
    }

    public function test_failed_audit_rolls_back_draft(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }

        $f = $this->fixture();
        DB::unprepared("CREATE TRIGGER reject_payslip_event BEFORE INSERT ON employee_change_events WHEN NEW.event_type = 'payslip_draft_created' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertStatus(500);
            $this->assertDatabaseCount('payslips', 0);
        } finally {
            DB::unprepared('DROP TRIGGER reject_payslip_event');
        }
    }

    public function test_changed_workdays_block_publish_and_unrelated_employee_cannot_read(): void
    {
        $f = $this->fixture();
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $this->payload($f['employee']))->assertCreated()->json('data.id');
        $assignment = EmployeeScheduleAssignment::query()->where('employee_id', $f['employee']->id)->firstOrFail();
        $schedule = AttendanceWorkSchedule::query()->findOrFail($assignment->work_schedule_id);
        $days = array_map(fn (int $day): array => ['day_of_week' => $day, 'is_working_day' => $day <= 6], range(1, 7));
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/schedules/'.$schedule->id.'/workday-versions', [
            'effective_date' => '2025-01-01', 'days' => $days,
        ])->assertCreated();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertStatus(409);
        $this->asUser($f['owner'], $f['tenant'])->putJson('/api/v1/payroll/payslips/'.$id, $this->updatePayload(1))->assertOk();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 2])->assertOk();
        $otherUser = User::factory()->create(['email_verified_at' => now()]);
        $otherEmployee = Employee::factory()->forTenant($f['tenant'])->create();
        EmployeeUserLink::factory()->create([
            'tenant_id' => $f['tenant']->id, 'employee_id' => $otherEmployee->id, 'user_id' => $otherUser->id,
            'created_by_user_id' => $f['owner']->id, 'effective_from' => '2025-01-01',
        ]);
        $this->asUser($otherUser, $f['tenant'])->getJson('/api/v1/payroll/me/payslips')->assertOk()->assertJsonCount(0, 'data');
        $this->asUser($otherUser, $f['tenant'])->getJson('/api/v1/payroll/me/payslips/'.$id)->assertForbidden();
        $this->asUser($otherUser, $f['tenant'])->get('/api/v1/payroll/me/payslips/'.$id.'/pdf')->assertForbidden();
        DB::table('tenant_memberships')->where('tenant_id', $f['tenant']->id)->where('user_id', $f['employee_user']->id)->update(['status' => 'revoked']);
        $this->asUser($f['employee_user'], $f['tenant'])->getJson('/api/v1/payroll/me/payslips/'.$id)->assertNotFound();
    }

    public function test_workday_and_salary_history_are_required_and_audit_failure_rolls_back_publication(): void
    {
        $f = $this->fixture();
        $body = $this->payload($f['employee']);
        $version = PayrollWorkdayVersion::query()->where('tenant_id', $f['tenant']->id)->firstOrFail();
        $version->update(['days' => array_map(fn (int $day): array => ['day_of_week' => $day, 'is_working_day' => false], range(1, 7))]);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('period');
        $version->delete();
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertUnprocessable()->assertJsonValidationErrors('period');
        PayrollWorkdayVersion::factory()->create([
            'tenant_id' => $f['tenant']->id, 'work_schedule_id' => $version->work_schedule_id,
            'created_by_user_id' => $f['owner']->id, 'effective_date' => '2025-01-01',
        ]);
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips', $body)->assertCreated()->json('data.id');
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }
        DB::unprepared("CREATE TRIGGER reject_publish_event BEFORE INSERT ON employee_change_events WHEN NEW.event_type = 'payslip_published' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/payroll/payslips/'.$id.'/publish', ['expected_version' => 1])->assertStatus(500);
            $this->assertDatabaseHas('payslips', ['id' => $id, 'status' => 'draft', 'version' => 1]);
        } finally {
            DB::unprepared('DROP TRIGGER reject_publish_event');
        }
    }

    /** @return array{tenant: Tenant, owner: User, employee_user: User, employee: Employee} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        CompanyProfile::factory()->forTenant($tenant)->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $employee = Employee::factory()->forTenant($tenant)->create(['join_date' => '2025-01-15']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $user->id,
            'created_by_user_id' => $owner->id, 'effective_from' => '2025-01-15',
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'work_schedule_id' => $schedule->id,
            'effective_from' => '2025-01-15', 'created_by_user_id' => $owner->id,
        ]);
        PayrollWorkdayVersion::factory()->forSchedule($schedule, $owner)->create(['effective_date' => '2025-01-01']);
        EmployeeSalary::factory()->forEmployee($employee, $owner)->create(['effective_date' => '2025-01-15', 'monthly_amount' => '2300.00']);

        return ['tenant' => $tenant, 'owner' => $owner, 'employee_user' => $user, 'employee' => $employee];
    }

    /** @return array<string, mixed> */
    private function payload(Employee $employee): array
    {
        return [
            'employee_id' => $employee->id, 'period' => '2025-01',
            'allowances' => [['name' => 'Allowance', 'amount' => '100.00']],
            'deductions' => [['name' => 'Deduction', 'amount' => '50.00']],
        ];
    }

    /** @return array<string, mixed> */
    private function updatePayload(int $version): array
    {
        return [
            'expected_version' => $version, 'allowances' => [['name' => 'Allowance', 'amount' => '100.00']],
            'deductions' => [['name' => 'Deduction', 'amount' => '50.00']],
        ];
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }
}
