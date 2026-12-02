<?php

namespace Tests\Feature;

use App\Models\AttendanceLocationSetting;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\AdditionalLocationAssignmentService;
use App\Services\Attendance\AttendanceSchedulingService;
use App\Services\HrCore\OrganizationService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdditionalLocationAssignmentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_create_update_and_archive_preserve_audited_history(): void
    {
        [$service, $employee, $location, $actor] = $this->fixture();
        $assignment = $service->create($employee->id, [
            'work_location_id' => $location->id,
            'effective_from' => '2026-12-03',
            'effective_to' => null,
        ], $actor->id);
        $service->update($employee->id, $assignment->id, ['effective_from' => '2026-12-04'], $actor->id);
        $event = $employee->changeEvents()->where('event_type', 'attendance_location_updated')->firstOrFail();
        $this->assertSame('2026-12-03', $event->context['before']['effective_from']);
        $this->assertSame('2026-12-04', $event->context['after']['effective_from']);
        $service->archive($employee->id, $assignment->id, $actor->id);
        $service->archive($employee->id, $assignment->id, $actor->id);
        $this->assertNotNull($assignment->fresh()->archived_at);
        $this->assertSame(1, $employee->changeEvents()->where('event_type', 'attendance_location_archived')->count());
    }

    public function test_rejects_overlapping_periods_but_allows_adjacent_dates(): void
    {
        [$service, $employee, $location, $actor] = $this->fixture();
        $base = ['work_location_id' => $location->id, 'effective_from' => '2026-12-03', 'effective_to' => '2026-12-10'];
        $service->create($employee->id, $base, $actor->id);
        $service->create($employee->id, [...$base, 'effective_from' => '2026-12-11', 'effective_to' => null], $actor->id);
        $this->expectException(ValidationException::class);
        $service->create($employee->id, [...$base, 'effective_from' => '2026-12-10', 'effective_to' => '2026-12-11'], $actor->id);
    }

    public function test_past_assignment_start_is_rejected_using_location_time(): void
    {
        [$service, $employee, $location, $actor] = $this->fixture();
        $this->expectException(ValidationException::class);
        $service->create($employee->id, ['work_location_id' => $location->id, 'effective_from' => '2026-12-01'], $actor->id);
    }

    public function test_cannot_edit_assignment_that_has_started(): void
    {
        [$service, $employee, $location, $actor] = $this->fixture();
        $assignment = $service->create($employee->id, ['work_location_id' => $location->id, 'effective_from' => '2026-12-02'], $actor->id);
        $this->expectException(ValidationException::class);
        $service->update($employee->id, $assignment->id, ['effective_to' => '2026-12-05'], $actor->id);
    }

    public function test_location_from_another_tenant_is_not_found(): void
    {
        [$service, $employee, , $actor] = $this->fixture();
        $foreign = Tenant::factory()->create();
        $location = WorkLocation::factory()->forTenant($foreign)->create();
        $this->expectException(ModelNotFoundException::class);
        $service->create($employee->id, ['work_location_id' => $location->id, 'effective_from' => '2026-12-03'], $actor->id);
    }

    public function test_assigned_location_geofence_and_timezone_are_locked_until_archival(): void
    {
        [$service, $employee, $location, $actor] = $this->fixture();
        $assignment = $service->create($employee->id, [
            'work_location_id' => $location->id, 'effective_from' => '2026-12-03',
        ], $actor->id);
        $organization = app(OrganizationService::class);
        $scheduling = app(AttendanceSchedulingService::class);
        $organization->updateWorkLocation($location->id, ['name' => 'Updated']);
        $organization->updateWorkLocation($location->id, ['latitude' => -6.2]);
        $scheduling->saveLocationSettings($location->id, ['timezone' => 'Asia/Jakarta']);
        try {
            $organization->updateWorkLocation($location->id, ['geofence_radius_meters' => 200]);
            $this->fail('Geofence changes must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('work_location', $exception->errors());
        }
        try {
            $scheduling->saveLocationSettings($location->id, ['timezone' => 'Asia/Jayapura']);
            $this->fail('Timezone changes must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('timezone', $exception->errors());
        }
        $service->archive($employee->id, $assignment->id, $actor->id);
        $organization->updateWorkLocation($location->id, ['geofence_radius_meters' => 200]);
        $scheduling->saveLocationSettings($location->id, ['timezone' => 'Asia/Jayapura']);
        $this->assertSame(200, (int) $location->fresh()->geofence_radius_meters);
        $this->assertSame('Asia/Jayapura', $location->fresh()->attendanceSettings->timezone);
    }

    private function fixture(): array
    {
        Carbon::setTestNow('2026-12-01T18:30:00Z');
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant);
        $actor = User::factory()->create();
        $actor->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create(['status' => 'active']);
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2, 'longitude' => 106.8, 'geofence_radius_meters' => 100, 'is_active' => true,
        ]);
        AttendanceLocationSetting::factory()->create([
            'tenant_id' => $tenant->id, 'work_location_id' => $location->id, 'timezone' => 'Asia/Jakarta',
        ]);

        return [app(AdditionalLocationAssignmentService::class), $employee, $location, $actor];
    }
}
