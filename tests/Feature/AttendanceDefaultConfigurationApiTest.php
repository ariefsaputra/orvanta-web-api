<?php

namespace Tests\Feature;

use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceDefaultConfigurationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_prepare_and_persist_a_default_through_the_api(): void
    {
        [$owner, $tenant] = $this->createOwner();

        $locationId = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/work-locations', [
                'code' => 'MAIN', 'name' => 'Main Office', 'address' => '',
                'latitude' => -6.2, 'longitude' => 106.8, 'geofence_radius_meters' => 100,
            ])->assertCreated()->json('data.id');

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/work-locations?is_active=1&page=1&per_page=100')
            ->assertOk()->assertJsonPath('data.0.id', $locationId)
            ->assertJsonPath('data.0.is_active', true);
        $this->forTenant($owner, $tenant)
            ->putJson("/api/v1/attendance/locations/{$locationId}/settings", [
                'timezone' => 'Asia/Jakarta',
            ])->assertOk()->assertJsonPath('data.timezone', 'Asia/Jakarta');

        $shiftId = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/shifts', [
                'code' => 'DAY', 'name' => 'Day Shift', 'kind' => 'fixed',
                'start_time' => '08:00', 'end_time' => '17:00', 'ends_next_day' => false,
                'late_grace_minutes' => 5, 'early_departure_grace_minutes' => 0, 'breaks' => [],
            ])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/shifts?is_active=1&page=1&per_page=100')
            ->assertOk()->assertJsonPath('data.0.id', $shiftId);

        $days = [];
        for ($day = 1; $day <= 7; $day++) {
            $days[] = [
                'day_of_week' => $day,
                'is_working_day' => $day <= 5,
                'shift_id' => $day <= 5 ? $shiftId : null,
            ];
        }
        $scheduleId = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/schedules', [
                'code' => 'WEEK', 'name' => 'Weekly', 'days' => $days,
            ])->assertCreated()->assertJsonPath('data.days.0.shift_id', $shiftId)->json('data.id');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/schedules?is_active=1&page=1&per_page=100')
            ->assertOk()->assertJsonPath('data.0.id', $scheduleId);

        $versionId = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $locationId,
                'work_schedule_id' => $scheduleId,
            ])->assertCreated()->json('data.id');

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/default-configurations')
            ->assertOk()
            ->assertJsonPath('data.active.id', $versionId)
            ->assertJsonPath('data.active.work_location.id', $locationId)
            ->assertJsonPath('data.active.work_schedule.id', $scheduleId);
        $this->assertDatabaseHas('attendance_default_configurations', [
            'id' => $versionId,
            'tenant_id' => $tenant->id,
            'work_location_id' => $locationId,
            'work_schedule_id' => $scheduleId,
        ]);
    }

    public function test_owner_can_read_and_append_effective_default_versions(): void
    {
        [$owner, $tenant] = $this->createOwner();
        [$location, $schedule, $shift] = $this->configurationChoices($tenant);

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/default-configurations')
            ->assertOk()
            ->assertJsonPath('data.active', null)
            ->assertJsonPath('data.upcoming', null)
            ->assertJsonPath('data.next_effective_from', null);

        $first = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $location->id,
                'work_schedule_id' => $schedule->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.work_location.id', $location->id)
            ->assertJsonPath('data.work_location.geofence_radius_meters', 100)
            ->assertJsonPath('data.work_schedule.id', $schedule->id)
            ->assertJsonPath('data.work_schedule.days.3.shift_id', $shift->id)
            ->assertJsonPath('data.company_timezone', 'Asia/Jakarta');

        $second = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $location->id,
                'work_schedule_id' => $schedule->id,
            ])
            ->assertCreated();

        $this->assertGreaterThan(
            $first->json('data.effective_from'),
            $second->json('data.effective_from'),
        );
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/default-configurations')
            ->assertOk()
            ->assertJsonPath('data.active.id', $first->json('data.id'))
            ->assertJsonPath('data.upcoming.id', $second->json('data.id'));

        $third = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $location->id,
                'work_schedule_id' => $schedule->id,
            ])->assertCreated();
        $this->assertGreaterThan($second->json('data.effective_from'), $third->json('data.effective_from'));
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/attendance/default-configurations')
            ->assertOk()
            ->assertJsonPath('data.upcoming.id', $second->json('data.id'));

        $this->assertDatabaseCount('attendance_default_configurations', 3);
        $this->assertDatabaseCount('attendance_configuration_events', 3);
    }

    public function test_default_configuration_rejects_foreign_or_unconfigured_resources(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $foreignTenant = Tenant::factory()->create();
        $foreignLocation = WorkLocation::factory()->forTenant($foreignTenant)->create();
        [, $schedule] = $this->configurationChoices($tenant);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $foreignLocation->id,
                'work_schedule_id' => $schedule->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('work_location_id');

        $locationWithoutAttendanceSettings = WorkLocation::factory()
            ->forTenant($tenant)
            ->create();
        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => $locationWithoutAttendanceSettings->id,
                'work_schedule_id' => $schedule->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('work_location_id');

        $this->assertDatabaseCount('attendance_default_configurations', 0);
    }

    public function test_employee_cannot_read_or_change_company_defaults(): void
    {
        $tenant = Tenant::factory()->create();
        $employee = User::factory()->create();
        $employee->tenants()->attach($tenant->id, ['role' => 'employee']);

        $this->forTenant($employee, $tenant)
            ->getJson('/api/v1/attendance/default-configurations')
            ->assertForbidden();
        $this->forTenant($employee, $tenant)
            ->postJson('/api/v1/attendance/default-configurations', [
                'work_location_id' => '50000000-0000-4000-8000-000000000001',
                'work_schedule_id' => '50000000-0000-4000-8000-000000000002',
            ])
            ->assertForbidden();
    }

    /**
     * @return array{User, Tenant}
     */
    private function createOwner(): array
    {
        $owner = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);

        return [$owner, $tenant];
    }

    /**
     * @return array{WorkLocation, AttendanceWorkSchedule, AttendanceShift}
     */
    private function configurationChoices(Tenant $tenant): array
    {
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2,
            'longitude' => 106.8,
            'geofence_radius_meters' => 100,
        ]);
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $location->id,
            'timezone' => 'Asia/Jakarta',
        ]);

        $shift = AttendanceShift::factory()->forTenant($tenant)->create();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $now = now();
        $days = [];
        for ($day = 1; $day <= 7; $day++) {
            $days[] = [
                'tenant_id' => $tenant->id,
                'work_schedule_id' => $schedule->id,
                'day_of_week' => $day,
                'is_working_day' => $day <= 5,
                'shift_id' => $day <= 5 ? $shift->id : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('attendance_work_schedule_days')->insert($days);

        return [$location, $schedule, $shift];
    }

    private function forTenant(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id);
    }
}
