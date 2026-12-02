<?php

namespace Tests\Feature;

use App\Models\AttendanceWorkSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class AttendanceDefaultConfigurationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_versions_are_unique_by_tenant_and_effective_date(): void
    {
        $row = $this->configuration();
        DB::table('attendance_default_configurations')->insert($row);
        $this->assertDatabaseHas('attendance_default_configurations', [
            'tenant_id' => $row['tenant_id'],
            'effective_from' => $row['effective_from'],
        ]);

        $this->expectException(QueryException::class);
        DB::table('attendance_default_configurations')->insert([...$row, 'id' => (string) Str::uuid()]);
    }

    public function test_default_references_cannot_cross_tenants(): void
    {
        $row = $this->configuration();
        $foreign = Tenant::factory()->create();
        $foreignLocation = WorkLocation::factory()->forTenant($foreign)->create();
        $row['work_location_id'] = $foreignLocation->id;

        $this->expectException(QueryException::class);
        DB::table('attendance_default_configurations')->insert($row);
    }

    public function test_default_schedule_cannot_cross_tenants(): void
    {
        $row = $this->configuration();
        $foreign = Tenant::factory()->create();
        $foreignSchedule = AttendanceWorkSchedule::factory()->forTenant($foreign)->create();
        $row['work_schedule_id'] = $foreignSchedule->id;

        $this->expectException(QueryException::class);
        DB::table('attendance_default_configurations')->insert($row);
    }

    public function test_default_actor_must_belong_to_the_tenant(): void
    {
        $row = $this->configuration();
        $row['created_by_user_id'] = User::factory()->create()->id;

        $this->expectException(QueryException::class);
        DB::table('attendance_default_configurations')->insert($row);
    }

    public function test_migration_refuses_to_delete_configuration_history_on_rollback(): void
    {
        DB::table('attendance_default_configurations')->insert($this->configuration());
        $migration = require database_path('migrations/2026_12_01_053552_create_attendance_default_configurations_table.php');

        $this->expectException(LogicException::class);
        $migration->down();
    }

    private function configuration(): array
    {
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create();
        $actor->tenants()->attach($tenant->id, ['role' => 'hr']);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $location = WorkLocation::factory()->forTenant($tenant)->create();

        return [
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'work_schedule_id' => $schedule->id,
            'work_location_id' => $location->id,
            'effective_from' => '2026-12-01',
            'company_timezone' => 'Asia/Jakarta',
            'created_by_user_id' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
