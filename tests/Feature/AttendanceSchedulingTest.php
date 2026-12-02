<?php

namespace Tests\Feature;

use App\Models\AttendanceDefaultConfiguration;
use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\ScheduleResolutionService;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceSchedulingTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_configure_location_shifts_schedules_and_assignments(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $location = WorkLocation::factory()->forTenant($tenant)->create();
        $employee = Employee::factory()->forTenant($tenant)->create();
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->getKey(),
            'effective_from' => today()->toDateString(),
        ]);

        $this->forTenant($owner, $tenant)
            ->putJson("/api/v1/attendance/locations/{$location->id}/settings", [
                'timezone' => 'Asia/Jakarta',
            ])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Jakarta');
        $this->forTenant($owner, $tenant)
            ->putJson("/api/v1/attendance/locations/{$location->id}/settings", [
                'timezone' => 'Mars/Olympus',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('timezone');

        $shift = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/shifts', [
                'code' => 'day-a',
                'name' => 'Day shift',
                'kind' => 'fixed',
                'start_time' => '09:00',
                'end_time' => '17:00',
                'ends_next_day' => false,
                'breaks' => [
                    [
                        'start_offset_minutes' => 240,
                        'end_offset_minutes' => 285,
                        'is_paid' => false,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'DAY-A')
            ->assertJsonStructure(['data' => ['breaks']]);
        $this->assertDatabaseHas('attendance_shift_breaks', [
            'tenant_id' => $tenant->id,
            'shift_id' => $shift->json('data.id'),
            'end_offset_minutes' => 285,
        ]);
        $shiftModel = AttendanceShift::query()->findOrFail($shift->json('data.id'));
        $this->assertCount(1, $shiftModel->load('breaks')->breaks);
        $this->assertSame(285, $shift->json('data.breaks.0.end_offset_minutes'));

        $workDays = [];
        for ($day = 1; $day <= 7; $day++) {
            $workDays[] = [
                'day_of_week' => $day,
                'is_working_day' => $day === today()->isoWeekday(),
                'shift_id' => $day === today()->isoWeekday() ? $shift->json('data.id') : null,
            ];
        }

        $schedule = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/schedules', [
                'code' => 'weekday',
                'name' => 'Weekday schedule',
                'days' => $workDays,
            ])
            ->assertCreated()
            ->assertJsonCount(7, 'data.days');

        $assignment = $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$employee->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->json('data.id'),
                'effective_from' => today()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.employee_id', $employee->id);

        $nextEffectiveDate = today()->addDay()->toDateString();
        $nextAssignment = $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$employee->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->json('data.id'),
                'effective_from' => $nextEffectiveDate,
            ])
            ->assertCreated()
            ->assertJsonPath('data.employee_id', $employee->id);

        $this->assertSame(
            today()->toDateString(),
            EmployeeScheduleAssignment::query()
                ->findOrFail($assignment->json('data.id'))
                ->effective_to
                ->toDateString(),
        );
        $this->assertDatabaseHas('employee_schedule_assignments', [
            'id' => $nextAssignment->json('data.id'),
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
        ]);

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$employee->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->json('data.id'),
                'effective_from' => $nextEffectiveDate,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->forTenant($owner, $tenant)
            ->getJson("/api/v1/attendance/employees/{$employee->id}/schedule-assignments")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_tenant_cannot_read_or_assign_foreign_schedule_resources(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $foreignTenant = Tenant::factory()->create();
        $foreignShift = AttendanceShift::factory()->forTenant($foreignTenant)->create();
        $foreignSchedule = AttendanceWorkSchedule::factory()->forTenant($foreignTenant)->create();
        $localEmployee = Employee::factory()->forTenant($tenant)->create();
        $foreignEmployee = Employee::factory()->forTenant($foreignTenant)->create();
        $foreignLocation = WorkLocation::factory()->forTenant($foreignTenant)->create();

        $this->forTenant($owner, $tenant)
            ->getJson("/api/v1/attendance/shifts/{$foreignShift->id}")
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->getJson("/api/v1/attendance/locations/{$foreignLocation->id}/settings")
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$localEmployee->id}/schedule-assignments", [
                'work_schedule_id' => $foreignSchedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$foreignEmployee->id}/schedule-assignments", [
                'work_schedule_id' => $foreignSchedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertNotFound();

        $foreignDays = [];
        for ($day = 1; $day <= 7; $day++) {
            $foreignDays[] = [
                'day_of_week' => $day,
                'is_working_day' => $day === 1,
                'shift_id' => $day === 1 ? $foreignShift->id : null,
            ];
        }
        DB::table('attendance_work_schedule_days')->insert(array_map(
            fn (array $day): array => [
                'tenant_id' => $foreignTenant->id,
                'work_schedule_id' => $foreignSchedule->id,
                ...$day,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            $foreignDays,
        ));

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/schedules', [
                'code' => 'FOREIGN',
                'name' => 'Foreign shift',
                'days' => $foreignDays,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('days');
    }

    public function test_schedule_assignment_requires_active_employee_and_valid_effective_hr_location(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $activeEmployeeWithoutHrAssignment = Employee::factory()->forTenant($tenant)->create();
        $inactiveEmployee = Employee::factory()->forTenant($tenant)->create([
            'status' => 'inactive',
        ]);
        $employeeWithInactiveLocation = Employee::factory()->forTenant($tenant)->create();
        $futureJoinDateEmployee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => today()->addDay()->toDateString(),
        ]);
        $inactiveLocation = WorkLocation::factory()->forTenant($tenant)->create([
            'is_active' => false,
        ]);
        $activeLocation = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $activeLocation->id,
            'timezone' => 'UTC',
        ]);
        EmployeeAssignment::factory()->forEmployee($employeeWithInactiveLocation)->create([
            'work_location_id' => $inactiveLocation->id,
            'effective_from' => today()->toDateString(),
        ]);
        EmployeeAssignment::factory()->forEmployee($futureJoinDateEmployee)->create([
            'work_location_id' => $activeLocation->id,
            'effective_from' => today()->toDateString(),
        ]);

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$activeEmployeeWithoutHrAssignment->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$inactiveEmployee->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee');

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$employeeWithInactiveLocation->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->forTenant($owner, $tenant)
            ->postJson("/api/v1/attendance/employees/{$futureJoinDateEmployee->id}/schedule-assignments", [
                'work_schedule_id' => $schedule->id,
                'effective_from' => today()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->assertDatabaseCount('employee_schedule_assignments', 0);
    }

    public function test_flexible_shift_is_supported_and_inconsistent_definitions_are_rejected(): void
    {
        [$owner, $tenant] = $this->createOwner();

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/shifts', [
                'code' => 'FLEX-A',
                'name' => 'Flexible shift',
                'kind' => 'flexible',
                'earliest_start_time' => '08:00',
                'latest_start_time' => '10:00',
                'core_start_time' => '10:00',
                'core_end_time' => '16:00',
                'required_work_minutes' => 480,
                'breaks' => [
                    [
                        'start_offset_minutes' => 240,
                        'end_offset_minutes' => 285,
                        'is_paid' => false,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'flexible')
            ->assertJsonPath('data.start_time', null)
            ->assertJsonPath('data.required_work_minutes', 480);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/attendance/shifts', [
                'code' => 'BAD-FIXED',
                'name' => 'Invalid fixed shift',
                'kind' => 'fixed',
                'start_time' => '09:00',
                'end_time' => '09:00',
                'ends_next_day' => false,
                'breaks' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_employee_cannot_manage_schedules(): void
    {
        [, $tenant] = $this->createOwner();
        $employeeUser = User::factory()->create();
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);

        $this->forTenant($employeeUser, $tenant)
            ->getJson('/api/v1/attendance/shifts')
            ->assertForbidden();
    }

    public function test_schedule_resolution_uses_location_timezone_and_start_date_for_overnight_shift(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-11-01',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
            'effective_from' => '2026-11-01',
        ]);

        $location = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $location->id,
            'timezone' => 'America/New_York',
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->id,
            'effective_from' => '2026-01-01',
        ]);

        $shift = AttendanceShift::factory()->forTenant($tenant)->create([
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'ends_next_day' => true,
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->insertScheduleDays($tenant, $schedule, $shift, 7);
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule->id,
            'effective_from' => '2026-01-01',
        ]);

        app(TenantContext::class)->set($tenant);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-01T23:00:00-04:00'),
        );

        $this->assertTrue($resolution['eligible']);
        $this->assertSame('2026-11-01', $resolution['work_date']);
        $this->assertSame(7, $resolution['day_of_week']);
        $this->assertSame('2026-11-02T03:00:00+00:00', $resolution['scheduled_start_at']?->format(DATE_ATOM));
        $this->assertSame('2026-11-02T11:00:00+00:00', $resolution['scheduled_end_at']?->format(DATE_ATOM));
    }

    public function test_inactive_employee_is_not_eligible_for_schedule_resolution(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'status' => 'inactive',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
        ]);

        app(TenantContext::class)->set($tenant);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser($user);

        $this->assertFalse($resolution['eligible']);
        $this->assertSame('employee_not_active', $resolution['reason']);
    }

    public function test_schedule_resolution_requires_an_effective_hr_assignment(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-01-01',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
            'effective_from' => '2026-01-01',
        ]);

        app(TenantContext::class)->set($tenant);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertFalse($resolution['eligible']);
        $this->assertSame('hr_assignment_not_found', $resolution['reason']);

        $inactiveLocation = WorkLocation::factory()->forTenant($tenant)->create([
            'is_active' => false,
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $inactiveLocation->id,
            'effective_from' => '2026-01-01',
        ]);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertFalse($resolution['eligible']);
        $this->assertSame('hr_assignment_not_found', $resolution['reason']);

        $activeLocation = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $activeLocation->id,
            'timezone' => 'UTC',
        ]);
        EmployeeAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('employee_id', $employee->id)
            ->update(['work_location_id' => $activeLocation->id]);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertFalse($resolution['eligible']);
        $this->assertSame('schedule_assignment_not_found', $resolution['reason']);
    }

    public function test_company_defaults_fill_only_missing_employee_location_and_schedule(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-01-01',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
            'effective_from' => '2026-01-01',
        ]);

        $location = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $location->id,
            'timezone' => 'Asia/Jakarta',
        ]);
        $shift = AttendanceShift::factory()->forTenant($tenant)->create();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->insertScheduleDays($tenant, $schedule, $shift, 4);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => null,
            'effective_from' => '2026-01-01',
        ]);

        $configuration = AttendanceDefaultConfiguration::query()->create([
            'tenant_id' => $tenant->id,
            'work_schedule_id' => $schedule->id,
            'work_location_id' => $location->id,
            'effective_from' => '2026-01-01',
            'company_timezone' => 'Asia/Jakarta',
            'created_by_user_id' => $owner->id,
        ]);

        app(TenantContext::class)->set($tenant);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertTrue($resolution['eligible']);
        $this->assertSame($location->id, $resolution['work_location']?->id);
        $this->assertSame($schedule->id, $resolution['work_schedule']?->id);
        $this->assertNull($resolution['schedule_assignment']);
        $this->assertSame(
            $configuration->id,
            $resolution['default_configuration']?->id,
        );
        $this->assertSame('Asia/Jakarta', $resolution['timezone']);
        $this->assertSame('2026-11-12', $resolution['work_date']);
    }

    public function test_schedule_resolution_switches_effective_location_and_schedule_and_uses_updated_timezone(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-01-01',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
            'effective_from' => '2026-01-01',
        ]);

        $oldLocation = WorkLocation::factory()->forTenant($tenant)->create();
        $newLocation = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $oldLocation->id,
            'timezone' => 'Asia/Jakarta',
        ]);
        $newLocationSetting = AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $newLocation->id,
            'timezone' => 'America/Los_Angeles',
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $oldLocation->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-11-11',
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $newLocation->id,
            'effective_from' => '2026-11-12',
        ]);

        $oldShift = AttendanceShift::factory()->forTenant($tenant)->create([
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'ends_next_day' => false,
        ]);
        $newShift = AttendanceShift::factory()->forTenant($tenant)->create([
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'ends_next_day' => false,
        ]);
        $oldSchedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $newSchedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->insertScheduleDays($tenant, $oldSchedule, $oldShift, 3);
        $this->insertScheduleDays($tenant, $newSchedule, $newShift, 4);
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => $oldSchedule->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-11-11',
        ]);
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => $newSchedule->id,
            'effective_from' => '2026-11-12',
        ]);

        app(TenantContext::class)->set($tenant);
        $resolver = app(ScheduleResolutionService::class);
        $beforeChange = $resolver->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-11T12:00:00+00:00'),
        );
        $afterChange = $resolver->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertTrue($beforeChange['eligible']);
        $this->assertSame($oldLocation->id, $beforeChange['work_location']?->id);
        $this->assertSame($oldSchedule->id, $beforeChange['work_schedule']?->id);
        $this->assertSame('Asia/Jakarta', $beforeChange['timezone']);
        $this->assertSame('2026-11-11', $beforeChange['work_date']);

        $this->assertTrue($afterChange['eligible']);
        $this->assertSame($newLocation->id, $afterChange['work_location']?->id);
        $this->assertSame($newSchedule->id, $afterChange['work_schedule']?->id);
        $this->assertSame('America/Los_Angeles', $afterChange['timezone']);
        $this->assertSame('2026-11-12', $afterChange['work_date']);
        $this->assertSame('2026-11-12T17:00:00+00:00', $afterChange['scheduled_start_at']?->format(DATE_ATOM));

        $newLocationSetting->timezone = 'America/New_York';
        $newLocationSetting->save();
        $afterTimezoneChange = $resolver->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertSame('America/New_York', $afterTimezoneChange['timezone']);
        $this->assertSame('2026-11-12T14:00:00+00:00', $afterTimezoneChange['scheduled_start_at']?->format(DATE_ATOM));
        $this->assertDatabaseCount('employee_assignments', 2);
        $this->assertDatabaseCount('employee_schedule_assignments', 2);
    }

    public function test_flexible_schedule_resolution_is_eligible_without_fixed_boundaries(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-01-01',
        ]);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'created_by_user_id' => $owner->id,
            'effective_from' => '2026-01-01',
        ]);
        $location = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $location->id,
            'timezone' => 'UTC',
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->id,
            'effective_from' => '2026-01-01',
        ]);
        $shift = AttendanceShift::factory()->forTenant($tenant)->create([
            'kind' => AttendanceShift::KIND_FLEXIBLE,
            'start_time' => null,
            'end_time' => null,
            'ends_next_day' => null,
            'earliest_start_time' => '08:00:00',
            'latest_start_time' => '10:00:00',
            'core_start_time' => '10:00:00',
            'core_end_time' => '16:00:00',
            'required_work_minutes' => 480,
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->insertScheduleDays($tenant, $schedule, $shift, 4);
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule->id,
            'effective_from' => '2026-01-01',
        ]);

        app(TenantContext::class)->set($tenant);
        $resolution = app(ScheduleResolutionService::class)->resolveForUser(
            $user,
            new DateTimeImmutable('2026-11-12T12:00:00+00:00'),
        );

        $this->assertTrue($resolution['eligible']);
        $this->assertSame($shift->id, $resolution['shift']?->id);
        $this->assertNull($resolution['scheduled_start_at']);
        $this->assertNull($resolution['scheduled_end_at']);
    }

    public function test_local_time_resolver_handles_daylight_saving_gap_and_fold(): void
    {
        $resolver = new ScheduleTimeResolver;

        $this->assertSame(
            '2026-03-08T07:00:00+00:00',
            $resolver->localDateTimeToUtc('2026-03-08', '02:30', 'America/New_York')->format(DATE_ATOM),
        );
        $this->assertSame(
            '2026-11-01T05:30:00+00:00',
            $resolver->localDateTimeToUtc('2026-11-01', '01:30', 'America/New_York')->format(DATE_ATOM),
        );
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

    private function forTenant(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id);
    }

    private function insertScheduleDays(
        Tenant $tenant,
        AttendanceWorkSchedule $schedule,
        AttendanceShift $shift,
        int $workingDay,
    ): void {
        $now = now();
        for ($day = 1; $day <= 7; $day++) {
            DB::table('attendance_work_schedule_days')->insert([
                'tenant_id' => $tenant->id,
                'work_schedule_id' => $schedule->id,
                'day_of_week' => $day,
                'is_working_day' => $day === $workingDay,
                'shift_id' => $day === $workingDay ? $shift->id : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
