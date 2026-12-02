<?php

namespace Tests\Feature;

use App\Models\AttendanceLocationSetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceLocationAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_assigns_a_valid_location_without_losing_other_assignment_fields(): void
    {
        [$tenant, $hr, $employee, $assignment, $location] = $this->fixture();
        $response = $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)
            ->postJson('/api/v1/attendance/employees/'.$employee->id.'/work-location-assignments', [
                'work_location_id' => $location->id,
                'effective_from' => '2026-03-01',
            ])->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $response->assertJsonPath('data.department_id', $assignment->department_id)
            ->assertJsonPath('data.position_id', $assignment->position_id)
            ->assertJsonPath('data.manager_employee_id', $assignment->manager_employee_id)
            ->assertJsonPath('data.work_location_id', $location->id);
        $this->assertSame('2026-02-28', $assignment->fresh()->effective_to->toDateString());
        $this->assertDatabaseHas('employee_change_events', [
            'employee_id' => $employee->id,
            'actor_user_id' => $hr->id,
            'event_type' => 'assignment_changed',
        ]);
        $event = $employee->changeEvents()->where('event_type', 'assignment_changed')->firstOrFail();
        $this->assertSame(['work_location_id'], $event->changed_fields);
    }

    public function test_rejects_unauthorized_cross_tenant_and_incomplete_locations(): void
    {
        [$tenant, $hr, $employee, $assignment, $location] = $this->fixture();
        $path = '/api/v1/attendance/employees/'.$employee->id.'/work-location-assignments';
        $payload = ['work_location_id' => $location->id, 'effective_from' => '2026-03-01'];
        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'employee']);
        $this->actingAs($member)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, $payload)->assertForbidden();

        $foreign = Tenant::factory()->create();
        $foreignLocation = WorkLocation::factory()->forTenant($foreign)->create();
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, [
            ...$payload, 'work_location_id' => $foreignLocation->id,
        ])->assertNotFound();
        $foreignEmployee = Employee::factory()->forTenant($foreign)->create();
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)
            ->postJson('/api/v1/attendance/employees/'.$foreignEmployee->id.'/work-location-assignments', $payload)
            ->assertNotFound();
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $foreign->id)->postJson($path, $payload)->assertNotFound();
        $unverified = User::factory()->unverified()->create();
        $unverified->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->actingAs($unverified)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, $payload)->assertForbidden();
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, [
            ...$payload, 'department_id' => $assignment->department_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $location->update(['geofence_radius_meters' => null]);
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('work_location_id');
        $this->assertNull($assignment->fresh()->effective_to);
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, $payload)->assertNotFound();
    }

    public function test_location_change_requires_an_existing_assignment_and_does_not_replace_history(): void
    {
        [$tenant, $hr, $employee, $assignment, $location] = $this->fixture();
        $path = '/api/v1/attendance/employees/'.$employee->id.'/work-location-assignments';
        foreach (['2025-12-31', '2026-01-01'] as $date) {
            $this->actingAs($hr)->withHeader('X-Tenant-ID', $tenant->id)->postJson($path, [
                'work_location_id' => $location->id, 'effective_from' => $date,
            ])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        }
        $this->assertSame(1, $employee->assignments()->count());
        $this->assertNull($assignment->fresh()->effective_to);
    }

    public function test_hr_can_create_location_and_employee_schedule_without_owner_update_permissions(): void
    {
        [$tenant, $hr, $employee] = $this->fixture();
        $headers = ['X-Tenant-ID' => $tenant->id];
        $location = $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/work-locations', [
            'code' => 'EAST', 'name' => 'East office', 'latitude' => -5.0,
            'longitude' => 130.0, 'geofence_radius_meters' => 100,
        ])->assertCreated()->json('data.id');
        $this->actingAs($hr)->withHeaders($headers)->putJson('/api/v1/attendance/locations/'.$location.'/settings', [
            'timezone' => 'Asia/Jayapura',
        ])->assertOk();
        $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/employees/'.$employee->id.'/work-location-assignments', [
            'work_location_id' => $location, 'effective_from' => '2026-03-01',
        ])->assertCreated();
        $shift = $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/shifts', [
            'code' => 'DAY', 'name' => 'Day', 'kind' => 'fixed',
            'start_time' => '09:00', 'end_time' => '17:00', 'ends_next_day' => false, 'breaks' => [],
        ])->assertCreated()->json('data.id');
        $days = [];
        for ($day = 1; $day <= 7; $day++) {
            $days[] = ['day_of_week' => $day, 'is_working_day' => true, 'shift_id' => $shift];
        }
        $schedule = $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/schedules', [
            'code' => 'EAST', 'name' => 'East schedule', 'days' => $days,
        ])->assertCreated()->json('data.id');
        $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/employees/'.$employee->id.'/schedule-assignments', [
            'work_schedule_id' => $schedule, 'effective_from' => '2026-03-01',
        ])->assertCreated();
        $this->actingAs($hr)->withHeaders($headers)->patchJson('/api/v1/attendance/shifts/'.$shift, ['name' => 'Changed'])->assertForbidden();
        $this->actingAs($hr)->withHeaders($headers)->patchJson('/api/v1/work-locations/'.$location, ['name' => 'Changed'])->assertForbidden();
    }

    public function test_default_references_freeze_schedule_shift_location_and_timezone(): void
    {
        [$tenant, $hr, , , $location] = $this->fixture();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $headers = ['X-Tenant-ID' => $tenant->id];
        $shift = $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/shifts', [
            'code' => 'DEFAULT', 'name' => 'Default', 'kind' => 'fixed',
            'start_time' => '09:00', 'end_time' => '17:00', 'ends_next_day' => false, 'breaks' => [],
        ])->assertCreated()->json('data.id');
        $days = [];
        for ($day = 1; $day <= 7; $day++) {
            $days[] = ['day_of_week' => $day, 'is_working_day' => true, 'shift_id' => $shift];
        }
        $schedule = $this->actingAs($hr)->withHeaders($headers)->postJson('/api/v1/attendance/schedules', [
            'code' => 'DEFAULT', 'name' => 'Default', 'days' => $days,
        ])->assertCreated()->json('data.id');
        DB::table('attendance_default_configurations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'work_schedule_id' => $schedule,
            'work_location_id' => $location->id, 'effective_from' => '2026-03-01',
            'company_timezone' => 'Asia/Jakarta', 'created_by_user_id' => $hr->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($hr)->withHeaders($headers)->getJson('/api/v1/attendance/schedules/'.$schedule)
            ->assertOk()->assertJsonPath('data.name', 'Default');
        $this->actingAs($owner)->withHeaders($headers)->patchJson('/api/v1/attendance/shifts/'.$shift, ['name' => 'Changed'])
            ->assertUnprocessable()->assertJsonValidationErrors('shift');
        $this->actingAs($owner)->withHeaders($headers)->patchJson('/api/v1/attendance/schedules/'.$schedule, ['name' => 'Changed'])
            ->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->actingAs($owner)->withHeaders($headers)->patchJson('/api/v1/work-locations/'.$location->id, ['name' => 'Changed'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_location');
        $this->actingAs($hr)->withHeaders($headers)->putJson('/api/v1/attendance/locations/'.$location->id.'/settings', ['timezone' => 'Asia/Jayapura'])
            ->assertUnprocessable()->assertJsonValidationErrors('timezone');
    }

    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create(['join_date' => '2026-01-01', 'status' => 'active']);
        $manager = Employee::factory()->forTenant($tenant)->create(['join_date' => '2026-01-01', 'status' => 'active']);
        $department = Department::factory()->forTenant($tenant)->create();
        $position = Position::factory()->forTenant($tenant)->create(['department_id' => $department->id]);
        $assignment = EmployeeAssignment::factory()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'department_id' => $department->id,
            'position_id' => $position->id, 'manager_employee_id' => $manager->id,
            'work_location_id' => null, 'effective_from' => Carbon::parse('2026-01-01'), 'effective_to' => null,
        ]);
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2, 'longitude' => 106.8, 'geofence_radius_meters' => 100, 'is_active' => true,
        ]);
        AttendanceLocationSetting::factory()->create([
            'tenant_id' => $tenant->id, 'work_location_id' => $location->id, 'timezone' => 'Asia/Jakarta',
        ]);

        return [$tenant, $hr, $employee, $assignment, $location];
    }
}
