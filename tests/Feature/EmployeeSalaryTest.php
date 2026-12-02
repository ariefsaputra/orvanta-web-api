<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class EmployeeSalaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_record_and_read_retroactive_salary_revisions_without_overwriting_history(): void
    {
        $f = $this->fixture();
        $path = $this->path($f['employee']);
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, ['effective_date' => '2025-01-01', 'monthly_amount' => '5000000.50'])
            ->assertCreated()->assertJsonPath('data.monthly_amount', '5000000.50')
            ->assertJsonPath('data.currency', 'IDR')->assertJsonPath('data.revision', 1)->assertHeader('Cache-Control', 'no-store, private');
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, ['effective_date' => '2026-01-01', 'monthly_amount' => '6000000'])
            ->assertCreated()->assertJsonPath('data.revision', 1);
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, ['effective_date' => '2025-01-01', 'monthly_amount' => '5100000.75'])
            ->assertCreated()->assertJsonPath('data.revision', 2);
        $this->asUser($f['owner'], $f['tenant'])->getJson($path)->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.effective_date', '2026-01-01')
            ->assertJsonPath('data.1.revision', 2)->assertJsonPath('data.1.monthly_amount', '5100000.75')
            ->assertJsonPath('data.2.revision', 1)->assertJsonPath('data.2.monthly_amount', '5000000.50');
        $events = DB::table('employee_change_events')->where('employee_id', $f['employee']->id)->where('event_type', 'salary_recorded')->get();
        $this->assertCount(3, $events);
        $revisionEvent = $events->first(fn ($event): bool => json_decode($event->context, true, flags: JSON_THROW_ON_ERROR)['revision'] === 2);
        $this->assertNotNull($revisionEvent);
        $this->assertSame($f['owner']->id, $revisionEvent->actor_user_id);
        $context = json_decode($revisionEvent->context, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $context['revision']);
        $this->assertArrayNotHasKey('monthly_amount', $context);
    }

    public function test_salary_history_is_limited_to_active_owners_in_the_correct_tenant(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $path = $this->path($f['employee']);
        $payload = ['effective_date' => '2026-01-01', 'monthly_amount' => '5000000'];
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, $payload)->assertCreated();
        $this->asUser($f['employee_user'], $f['tenant'])->getJson($path)->assertForbidden();
        $this->asUser($f['employee_user'], $f['tenant'])->postJson($path, $payload)->assertForbidden();
        $this->asUser($foreign['owner'], $foreign['tenant'])->getJson($path)->assertNotFound();
        $this->asUser($foreign['owner'], $foreign['tenant'])->postJson($path, $payload)->assertNotFound();
        $f['owner']->forceFill(['account_status' => 'disabled'])->save();
        $this->asUser($f['owner'], $f['tenant'])->getJson($path)->assertUnauthorized();
        $f['owner']->forceFill(['account_status' => 'active'])->save();
        DB::table('tenant_memberships')->where('tenant_id', $f['tenant']->id)->where('user_id', $f['owner']->id)->update(['status' => 'revoked']);
        $this->asUser($f['owner'], $f['tenant'])->getJson($path)->assertNotFound();
        $this->assertDatabaseCount('employee_salaries', 1);
    }

    public function test_amount_and_identity_inputs_are_strictly_validated(): void
    {
        $f = $this->fixture();
        $path = $this->path($f['employee']);
        foreach (['0', '0.00', '-1', '1.999', '10000000000000000', '1e6', '01.00', 1.5] as $amount) {
            $this->asUser($f['owner'], $f['tenant'])->postJson($path, ['effective_date' => '2026-01-01', 'monthly_amount' => $amount])
                ->assertUnprocessable()->assertJsonValidationErrors('monthly_amount');
        }
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, [
            'effective_date' => '2026-02-30', 'monthly_amount' => '1.00',
            'tenant_id' => $f['tenant']->id, 'employee_id' => $f['employee']->id,
            'created_by_user_id' => $f['owner']->id, 'revision' => 1, 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors(['effective_date', 'tenant_id', 'employee_id', 'created_by_user_id', 'revision', 'currency']);
        $this->asUser($f['owner'], $f['tenant'])->postJson($path, ['effective_date' => '2026-01-01', 'monthly_amount' => '0.01'])
            ->assertCreated()->assertJsonPath('data.monthly_amount', '0.01');
    }

    public function test_failed_audit_insert_rolls_back_salary_creation(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }

        $f = $this->fixture();
        DB::unprepared("CREATE TRIGGER reject_salary_event BEFORE INSERT ON employee_change_events WHEN NEW.event_type = 'salary_recorded' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $this->asUser($f['owner'], $f['tenant'])->postJson($this->path($f['employee']), ['effective_date' => '2026-01-01', 'monthly_amount' => '1.00'])->assertStatus(500);
            $this->assertDatabaseCount('employee_salaries', 0);
            $this->assertSame(0, DB::table('employee_change_events')->where('event_type', 'salary_recorded')->count());
        } finally {
            DB::unprepared('DROP TRIGGER reject_salary_event');
        }
    }

    public function test_database_rejects_cross_tenant_salary_relationships(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        foreach ([
            ['tenant_id' => $f['tenant']->id, 'employee_id' => $foreign['employee']->id, 'created_by_user_id' => $f['owner']->id],
            ['tenant_id' => $f['tenant']->id, 'employee_id' => $f['employee']->id, 'created_by_user_id' => $foreign['owner']->id],
        ] as $attributes) {
            try {
                EmployeeSalary::factory()->create($attributes);
                $this->fail('Cross-tenant salary relationship must be rejected.');
            } catch (QueryException $exception) {
                $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('employee_salaries', 0);
    }

    public function test_migration_refuses_data_loss_and_can_be_reversed_when_empty(): void
    {
        $f = $this->fixture();
        $migration = require database_path('migrations/2026_11_14_144829_create_employee_salaries_table.php');
        $salary = EmployeeSalary::factory()->forEmployee($f['employee'], $f['owner'])->create();
        try {
            $migration->down();
            $this->fail('Salary data must not be dropped.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot roll back salary history', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('employee_salaries'));
        $salary->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('employee_salaries'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('employee_salaries'));
    }

    /** @return array{tenant: Tenant, owner: User, employee_user: User, employee: Employee} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $employeeUser = User::factory()->create(['email_verified_at' => now()]);
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);

        return [
            'tenant' => $tenant, 'owner' => $owner, 'employee_user' => $employeeUser,
            'employee' => Employee::factory()->forTenant($tenant)->create(),
        ];
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }

    private function path(Employee $employee): string
    {
        return '/api/v1/payroll/employees/'.$employee->id.'/salary-history';
    }
}
