<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\DemoSimulationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSimulationSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 02:00:00 UTC');
        putenv('DEMO_SEED_PASSWORD=simulation-password-only');
    }

    protected function tearDown(): void
    {
        putenv('DEMO_SEED_PASSWORD');
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_demo_data_is_usable_and_does_not_change_other_tenants_or_queue_email(): void
    {
        $other = Tenant::factory()->create(['name' => 'Existing tenant']);
        $existing = User::factory()->create();
        $this->seed(DemoSimulationSeeder::class);

        $owner = User::query()->where('email', 'owner@orvanta-demo.invalid')->firstOrFail();
        $employee = User::query()->where('email', 'employee1@orvanta-demo.invalid')->firstOrFail();
        $tenant = $employee->tenants()->firstOrFail();
        $this->assertTrue(Hash::check('simulation-password-only', $employee->password));
        $this->assertDatabaseHas('tenants', ['id' => $other->id, 'name' => 'Existing tenant']);
        $this->assertDatabaseHas('users', ['id' => $existing->id, 'email' => $existing->email]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('attendance_photos', 0);
        $this->assertDatabaseHas('leave_balances', ['tenant_id' => $tenant->id, 'allocated_days' => 12, 'reserved_days' => 1]);
        $this->assertDatabaseHas('payslips', ['tenant_id' => $tenant->id, 'status' => 'draft', 'net_amount' => '5000000.00']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $employee->email, 'password' => 'simulation-password-only', 'device_name' => 'Demo test',
        ])->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->actingAs($employee)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/attendance/me/profile')->assertOk();
        $this->actingAs($employee)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/attendance/me/today')->assertOk();
        $this->actingAs($employee)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/attendance/me/records')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.selfie.available', false);
        $this->actingAs($employee)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/leave/me/requests')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($employee)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/overtime/me/requests')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($owner)->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/payroll/payslips')->assertOk()->assertJsonCount(2, 'data');

        DB::table('tenants')->where('id', $tenant->id)->update(['name' => 'Modified demo tenant']);
        $this->seed(DemoSimulationSeeder::class);
        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'name' => 'Modified demo tenant']);
        $this->assertDatabaseCount('employees', 2);
        $this->assertDatabaseCount('attendance_records', 2);
    }

    public function test_demo_email_collision_aborts_without_creating_a_tenant(): void
    {
        User::factory()->create(['email' => 'employee1@orvanta-demo.invalid']);

        try {
            $this->seed(DemoSimulationSeeder::class);
            $this->fail('A colliding email must abort the seeder.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already in use', $exception->getMessage());
        }

        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_seeded_requests_and_payslip_can_follow_normal_workflows(): void
    {
        $this->seed(DemoSimulationSeeder::class);
        $owner = User::query()->where('email', 'owner@orvanta-demo.invalid')->firstOrFail();
        $tenant = $owner->tenants()->firstOrFail();
        $leave = DB::table('leave_requests')->where('tenant_id', $tenant->id)->first();
        $overtime = DB::table('overtime_requests')->where('tenant_id', $tenant->id)->first();
        $payslip = DB::table('payslips')->where('tenant_id', $tenant->id)->first();

        $this->actingAs($owner)->withHeader('X-Tenant-ID', $tenant->id)
            ->postJson("/api/v1/leave/requests/{$leave->id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('leave_balances', [
            'employee_id' => $leave->employee_id, 'reserved_days' => 0, 'used_days' => 1,
        ]);
        $this->actingAs($owner)->withHeader('X-Tenant-ID', $tenant->id)
            ->postJson("/api/v1/overtime/requests/{$overtime->id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($owner)->withHeader('X-Tenant-ID', $tenant->id)
            ->postJson("/api/v1/payroll/payslips/{$payslip->id}/publish", ['expected_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_failure_rolls_back_the_entire_demo_without_touching_existing_data(): void
    {
        $existing = Tenant::factory()->create(['name' => 'Existing tenant']);
        DB::unprepared("CREATE TRIGGER reject_demo_payslip BEFORE INSERT ON payslips BEGIN SELECT RAISE(ABORT, 'demo failure'); END");
        try {
            $this->seed(DemoSimulationSeeder::class);
            $this->fail('The injected failure must abort seeding.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('demo failure', $exception->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER reject_demo_payslip');
        }

        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseHas('tenants', ['id' => $existing->id, 'name' => 'Existing tenant']);
        $this->assertDatabaseCount('employees', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_rejects_production_and_missing_password(): void
    {
        $this->app['env'] = 'production';
        try {
            app(DemoSimulationSeeder::class)->run();
            $this->fail('Production must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('restricted', $exception->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        putenv('DEMO_SEED_PASSWORD');
        try {
            $this->seed(DemoSimulationSeeder::class);
            $this->fail('A missing password must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('DEMO_SEED_PASSWORD', $exception->getMessage());
        }
        $this->assertDatabaseCount('tenants', 0);
    }
}
