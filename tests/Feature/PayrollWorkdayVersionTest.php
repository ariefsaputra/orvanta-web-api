<?php

namespace Tests\Feature;

use App\Models\AttendanceWorkSchedule;
use App\Models\PayrollWorkdayVersion;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class PayrollWorkdayVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_records_baseline_and_retroactive_revision_without_changing_attendance_schedule(): void
    {
        $f = $this->fixture();
        $url = $this->path($f['schedule']);
        DB::table('attendance_work_schedule_days')->insert([
            'tenant_id' => $f['tenant']->id, 'work_schedule_id' => $f['schedule']->id,
            'day_of_week' => 1, 'is_working_day' => false, 'shift_id' => null,
        ]);
        $this->asUser($f['owner'], $f['tenant'])->patchJson('/api/v1/attendance/schedules/'.$f['schedule']->id, ['name' => 'Updated schedule'])->assertOk();
        $this->assertDatabaseCount('payroll_workday_versions', 0);
        $firstId = $this->asUser($f['owner'], $f['tenant'])->postJson($url, ['effective_date' => '2025-01-01', 'days' => $this->days()])
            ->assertCreated()->assertJsonPath('data.revision', 1)->json('data.id');
        $days = $this->days();
        $days[0]['is_working_day'] = false;
        $secondId = $this->asUser($f['owner'], $f['tenant'])->postJson($url, ['effective_date' => '2025-01-01', 'days' => array_reverse($days)])
            ->assertCreated()->assertJsonPath('data.revision', 2)->assertJsonPath('data.days.0.is_working_day', false)->json('data.id');
        $this->asUser($f['owner'], $f['tenant'])->postJson($url, ['effective_date' => '2026-01-01', 'days' => $this->days()])
            ->assertCreated()->assertJsonPath('data.revision', 1);
        $this->asUser($f['owner'], $f['tenant'])->getJson($url)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.effective_date', '2026-01-01')
            ->assertJsonPath('data.1.id', $secondId)->assertJsonPath('data.2.id', $firstId)
            ->assertJsonPath('data.2.days.0.is_working_day', true);
        $this->assertSame(0, (int) DB::table('attendance_work_schedule_days')->where('work_schedule_id', $f['schedule']->id)->value('is_working_day'));
        $this->assertDatabaseCount('attendance_records', 0);
        $events = DB::table('attendance_configuration_events')->where('subject_type', 'payroll_workday_version')->get();
        $this->assertCount(3, $events);
        $this->assertSame($f['owner']->id, $events->firstWhere('subject_id', $secondId)->actor_user_id);
    }

    public function test_authorization_and_foreign_key_tenant_isolation(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $url = $this->path($f['schedule']);
        $body = ['effective_date' => '2025-01-01', 'days' => $this->days()];
        $this->asUser($f['employee_user'], $f['tenant'])->getJson($url)->assertForbidden();
        $this->asUser($f['employee_user'], $f['tenant'])->postJson($url, $body)->assertForbidden();
        $this->asUser($foreign['owner'], $foreign['tenant'])->getJson($url)->assertNotFound();
        $this->asUser($foreign['owner'], $foreign['tenant'])->postJson($url, $body)->assertNotFound();
        $this->asUser($f['owner'], $f['tenant'])->postJson($url, $body)->assertCreated();
        DB::table('tenant_memberships')->where('tenant_id', $f['tenant']->id)->where('user_id', $f['owner']->id)->update(['status' => 'revoked']);
        $this->asUser($f['owner'], $f['tenant'])->postJson($url, $body)->assertNotFound();
        foreach ([
            ['tenant_id' => $f['tenant']->id, 'work_schedule_id' => $foreign['schedule']->id, 'created_by_user_id' => $f['owner']->id],
            ['tenant_id' => $f['tenant']->id, 'work_schedule_id' => $f['schedule']->id, 'created_by_user_id' => $foreign['owner']->id],
        ] as $attributes) {
            try {
                PayrollWorkdayVersion::factory()->create($attributes);
                $this->fail('Cross-tenant reference must be rejected.');
            } catch (QueryException $exception) {
                $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('payroll_workday_versions', 1);
    }

    public function test_incomplete_duplicate_and_spoofed_workday_inputs_are_rejected(): void
    {
        $f = $this->fixture();
        $url = $this->path($f['schedule']);
        $days = $this->days();
        $days[1]['day_of_week'] = 1;
        $this->asUser($f['owner'], $f['tenant'])->postJson($url, [
            'effective_date' => '2026-02-30', 'days' => $days, 'tenant_id' => $f['tenant']->id, 'revision' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors(['effective_date', 'days.0.day_of_week', 'tenant_id', 'revision']);
        $this->asUser($f['owner'], $f['tenant'])->postJson($url, [
            'effective_date' => '2026-01-01', 'days' => array_slice($this->days(), 0, 6),
        ])->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->assertDatabaseCount('payroll_workday_versions', 0);
    }

    public function test_audit_failure_rolls_back_version(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }
        $f = $this->fixture();
        DB::unprepared("CREATE TRIGGER reject_workday_event BEFORE INSERT ON attendance_configuration_events WHEN NEW.event_type = 'payroll_workday_recorded' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $this->asUser($f['owner'], $f['tenant'])->postJson($this->path($f['schedule']), ['effective_date' => '2025-01-01', 'days' => $this->days()])->assertStatus(500);
            $this->assertDatabaseCount('payroll_workday_versions', 0);
        } finally {
            DB::unprepared('DROP TRIGGER reject_workday_event');
        }
    }

    public function test_empty_migration_is_reversible_and_history_is_guarded(): void
    {
        $f = $this->fixture();
        $version = PayrollWorkdayVersion::factory()->forSchedule($f['schedule'], $f['owner'])->create();
        $migration = require database_path('migrations/2026_11_14_232815_create_payroll_workday_versions_table.php');
        try {
            $migration->down();
            $this->fail('History must not be dropped.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot roll back payroll workday history', $exception->getMessage());
        }
        $version->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('payroll_workday_versions'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('payroll_workday_versions'));
    }

    /** @return array{tenant: Tenant, owner: User, employee_user: User, schedule: AttendanceWorkSchedule} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $employeeUser = User::factory()->create(['email_verified_at' => now()]);
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);

        return [
            'tenant' => $tenant, 'owner' => $owner, 'employee_user' => $employeeUser,
            'schedule' => AttendanceWorkSchedule::factory()->forTenant($tenant)->create(),
        ];
    }

    /** @return list<array{day_of_week: int, is_working_day: bool}> */
    private function days(): array
    {
        return array_map(fn (int $day): array => ['day_of_week' => $day, 'is_working_day' => $day <= 5], range(1, 7));
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }

    private function path(AttendanceWorkSchedule $schedule): string
    {
        return '/api/v1/payroll/schedules/'.$schedule->id.'/workday-versions';
    }
}
