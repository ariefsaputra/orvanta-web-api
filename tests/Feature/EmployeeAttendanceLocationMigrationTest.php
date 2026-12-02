<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class EmployeeAttendanceLocationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_is_stored_within_its_tenant(): void
    {
        $assignment = $this->assignment();
        DB::table('employee_attendance_location_assignments')->insert($assignment);
        $this->assertDatabaseHas('employee_attendance_location_assignments', [
            'id' => $assignment['id'],
            'tenant_id' => $assignment['tenant_id'],
            'employee_id' => $assignment['employee_id'],
            'work_location_id' => $assignment['work_location_id'],
        ]);
    }

    public function test_employee_and_location_cannot_belong_to_another_tenant(): void
    {
        $assignment = $this->assignment();
        $foreign = Tenant::factory()->create();
        $assignment['work_location_id'] = WorkLocation::factory()->forTenant($foreign)->create()->id;
        $this->expectException(QueryException::class);
        DB::table('employee_attendance_location_assignments')->insert($assignment);
    }

    public function test_employee_reference_cannot_cross_tenants(): void
    {
        $assignment = $this->assignment();
        $foreign = Tenant::factory()->create();
        $assignment['employee_id'] = Employee::factory()->forTenant($foreign)->create()->id;
        $this->expectException(QueryException::class);
        DB::table('employee_attendance_location_assignments')->insert($assignment);
    }

    public function test_actor_must_belong_to_the_tenant(): void
    {
        $assignment = $this->assignment();
        $assignment['created_by_user_id'] = User::factory()->create()->id;
        $this->expectException(QueryException::class);
        DB::table('employee_attendance_location_assignments')->insert($assignment);
    }

    public function test_rollback_refuses_to_delete_assignment_history(): void
    {
        DB::table('employee_attendance_location_assignments')->insert($this->assignment());
        $migration = require database_path('migrations/2026_12_01_142339_create_employee_attendance_location_assignments_table.php');

        $this->expectException(LogicException::class);
        $migration->down();
    }

    private function assignment(): array
    {
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create();
        $actor->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create();
        $location = WorkLocation::factory()->forTenant($tenant)->create();

        return [
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_location_id' => $location->id,
            'effective_from' => '2027-01-01',
            'effective_to' => null,
            'created_by_user_id' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
