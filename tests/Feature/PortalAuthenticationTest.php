<?php

namespace Tests\Feature;

use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAttendanceLocationAssignment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PortalAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_view_login_and_cannot_access_dashboard(): void
    {
        $this->get('/portal')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Portal/Login'));
        $this->get('/portal/dashboard')->assertRedirect('/portal');
    }

    public function test_active_verified_owner_or_hr_can_log_in_and_out(): void
    {
        foreach (['owner', 'hr'] as $role) {
            $user = User::factory()->create();
            $user->tenants()->attach(Tenant::factory()->create(), ['role' => $role]);

            $this->post('/portal', ['email' => strtoupper($user->email), 'password' => 'password'])
                ->assertRedirect('/portal/dashboard');
            $this->assertAuthenticatedAs($user);
            $this->get('/portal/dashboard')->assertOk()->assertInertia(
                fn (Assert $page) => $page->component('Portal/Dashboard')->where('name', $user->name)
            );
            $this->post('/portal/logout')->assertRedirect('/portal');
            $this->assertGuest();
        }
    }

    public function test_dashboard_cards_use_real_tenant_summary_data(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 13)->setTime(8, 0));
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        Employee::factory()->forTenant($tenant)->create(['status' => 'active']);
        Employee::factory()->forTenant($tenant)->create(['status' => 'inactive']);
        $activeEmployee = Employee::factory()->forTenant($tenant)->create(['status' => 'active']);
        $leaveType = LeaveType::factory()->forTenant($tenant)->create();
        LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $activeEmployee->id,
            'leave_type_id' => $leaveType->id,
            'requested_by_user_id' => $owner->id,
            'start_date' => '2026-12-13',
            'end_date' => '2026-12-13',
            'reason' => 'Kepentingan keluarga',
            'status' => 'approved',
            'workflow_snapshot' => ['steps' => []],
            'submitted_at' => now(),
        ]);
        OvertimeRequest::factory()->forEmployee($activeEmployee, $owner)->create();

        $this->actingAs($owner)->get('/portal/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Portal/Dashboard')
                ->where('dashboard.active_employees', 2)
                ->where('dashboard.present_today', 0)
                ->where('dashboard.attendance_percentage', 0)
                ->where('dashboard.active_leave', 1)
                ->where('dashboard.pending_overtime', 1));
    }

    public function test_portal_login_can_remember_the_user(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['remember_token' => null]);
        $user->tenants()->attach($tenant, ['role' => 'owner']);

        $this->post('/portal', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => true,
        ])->assertRedirect('/portal/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_portal_login_does_not_remember_the_user_by_default(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['remember_token' => null]);
        $user->tenants()->attach($tenant, ['role' => 'owner']);

        $this->post('/portal', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => false,
        ])->assertRedirect('/portal/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->remember_token);
    }

    public function test_invalid_or_ineligible_accounts_cannot_log_in(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $employee = User::factory()->create();
        $employee->tenants()->attach($tenant, ['role' => 'employee']);
        $disabled = User::factory()->create(['account_status' => User::ACCOUNT_STATUS_DISABLED]);
        $disabled->tenants()->attach($tenant, ['role' => 'owner']);
        $unverified = User::factory()->unverified()->create();
        $unverified->tenants()->attach($tenant, ['role' => 'owner']);
        $revoked = User::factory()->create();
        $revoked->tenants()->attach($tenant, ['role' => 'owner', 'status' => 'revoked']);

        foreach ([[$owner, 'wrong-password'], [$employee, 'password'], [$disabled, 'password'], [$unverified, 'password'], [$revoked, 'password']] as [$user, $password]) {
            $this->post('/portal', ['email' => $user->email, 'password' => $password])->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_access_is_rechecked_when_membership_is_revoked(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $user->tenants()->attach($tenant, ['role' => 'owner']);
        $this->actingAs($user)->get('/portal/dashboard')->assertOk();

        DB::table('tenant_memberships')->where('user_id', $user->id)->where('tenant_id', $tenant->id)->update(['status' => 'revoked']);

        $this->get('/portal/dashboard')->assertForbidden();
    }

    public function test_portal_pages_require_an_active_administrator_membership(): void
    {
        $pages = [
            '/portal/karyawan' => 'Portal/Employees',
            '/portal/organisasi' => 'Portal/Organization',
            '/portal/absensi' => 'Portal/Attendance',
            '/portal/cuti' => 'Portal/Leave',
            '/portal/lembur' => 'Portal/Overtime',
            '/portal/penggajian' => 'Portal/Payroll',
            '/portal/laporan' => 'Portal/Reports',
            '/portal/pengaturan' => 'Portal/Settings',
        ];

        foreach ($pages as $url => $component) {
            $this->get($url)->assertRedirect('/portal');
        }

        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant, ['role' => 'hr']);
        $this->actingAs($user);

        foreach ($pages as $url => $component) {
            $this->get($url)->assertOk()->assertInertia(
                fn (Assert $page) => $page->component($component)
                    ->where('name', $user->name)
                    ->has('navigation.dashboard')
                    ->has('navigation.employees')
                    ->has('navigation.organization')
                    ->has('navigation.attendance')
                    ->has('navigation.leave')
                    ->has('navigation.overtime')
                    ->has('navigation.payroll')
                    ->has('navigation.reports')
                    ->has('navigation.settings')
            );
        }

        DB::table('tenant_memberships')->where('user_id', $user->id)->where('tenant_id', $tenant->id)->update(['status' => 'revoked']);

        foreach (array_keys($pages) as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/portal', ['email' => 'unknown@example.test', 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
        }

        $this->post('/portal', ['email' => 'unknown@example.test', 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_owner_can_manage_employees_using_existing_archive_rules(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $this->actingAs($owner);

        $payload = ['employee_number' => 'EMP-01', 'first_name' => 'Example', 'join_date' => '2026-01-02'];
        $this->post("/portal/karyawan/{$tenant->id}", $payload)->assertRedirect("/portal/karyawan?tenant={$tenant->id}");
        $employee = Employee::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('EMP-01', $employee->employee_number);
        Employee::factory()->forTenant($tenant)->create(['employee_number' => 'ABC', 'first_name' => 'Another', 'last_name' => 'Person', 'display_name' => null, 'email' => 'another@example.test']);

        $this->get("/portal/karyawan?tenant={$tenant->id}&search=0")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->component('Portal/Employees')
                ->where('selectedTenantId', $tenant->id)
                ->where('employees.total', 1)
                ->where('employees.data.0.id', $employee->id)
                ->where('canEdit', true));
        $this->post("/portal/karyawan/{$tenant->id}", $payload)->assertSessionHasErrors('employee_number');
        $this->patch("/portal/karyawan/{$tenant->id}/{$employee->id}", ['first_name' => 'Updated'])
            ->assertRedirect("/portal/karyawan?tenant={$tenant->id}");
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'first_name' => 'Updated']);

        $this->delete("/portal/karyawan/{$tenant->id}/{$employee->id}")->assertSessionHasErrors('employee');
        $this->patch("/portal/karyawan/{$tenant->id}/{$employee->id}/status", ['status' => 'resigned'])->assertRedirect();
        $this->patch("/portal/karyawan/{$tenant->id}/{$employee->id}/status", ['status' => 'active'])->assertSessionHasErrors('status');
        $this->delete("/portal/karyawan/{$tenant->id}/{$employee->id}")->assertRedirect();
        $this->assertSoftDeleted('employees', ['id' => $employee->id]);
    }

    public function test_employee_management_checks_roles_and_tenant_on_every_request(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $hr->tenants()->attach($other, ['role' => 'owner']);
        $foreignEmployee = Employee::factory()->forTenant($other)->create();
        $this->actingAs($hr);

        $this->get('/portal/karyawan')->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('selectedTenantId', null)->where('employees', null)->has('tenants', 2)
        );
        $this->post("/portal/karyawan/{$tenant->id}", ['employee_number' => 'HR-1', 'first_name' => 'Example', 'join_date' => '2026-01-02'])
            ->assertRedirect();
        $employee = Employee::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->get("/portal/karyawan?tenant={$tenant->id}")->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('canEdit', false)->where('employees.total', 1)->where('employees.data.0.id', $employee->id)
        );
        $this->patch("/portal/karyawan/{$tenant->id}/{$employee->id}", ['first_name' => 'Forbidden'])->assertForbidden();
        $this->patch("/portal/karyawan/{$tenant->id}/{$employee->id}/status", ['status' => 'resigned'])->assertForbidden();
        $this->delete("/portal/karyawan/{$tenant->id}/{$employee->id}")->assertForbidden();
        $this->patch("/portal/karyawan/{$other->id}/{$employee->id}", ['first_name' => 'Forbidden'])->assertNotFound();
        $this->patch("/portal/karyawan/{$other->id}/{$foreignEmployee->id}", ['first_name' => 'Allowed'])->assertRedirect();

        $hr->tenants()->updateExistingPivot($other->id, ['status' => 'revoked']);
        $this->get("/portal/karyawan?tenant={$other->id}")->assertNotFound();
        $this->patch("/portal/karyawan/{$other->id}/{$foreignEmployee->id}", ['first_name' => 'Forbidden'])->assertNotFound();
        $this->assertDatabaseHas('employees', ['id' => $foreignEmployee->id, 'first_name' => 'Allowed']);
    }

    public function test_owner_can_record_and_archive_experimental_additional_locations(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(8, 0));
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $employee = Employee::factory()->forTenant($tenant)->create(['status' => 'active']);
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2, 'longitude' => 106.8, 'geofence_radius_meters' => 100,
        ]);
        AttendanceLocationSetting::factory()->forWorkLocation($location)->create();
        $unconfigured = WorkLocation::factory()->forTenant($tenant)->create();
        $path = "/portal/karyawan/{$tenant->id}/{$employee->id}/profil";
        $action = "/portal/karyawan/{$tenant->id}/{$employee->id}/lokasi-tambahan";
        $this->actingAs($owner)->get($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->component('Portal/EmployeeProfile')
                ->where('employee.employee_number', $employee->employee_number)
                ->where('canAssign', true)->has('locations', 1)->where('locations.0.id', $location->id)->has('assignments', 0));
        $payload = ['work_location_id' => $location->id, 'effective_from' => '2026-12-03', 'effective_to' => '2026-12-10'];
        $this->post($action, [...$payload, 'work_location_id' => $unconfigured->id])->assertSessionHasErrors('work_location_id');
        $this->post($action, [...$payload, 'effective_from' => '2026-11-30'])->assertSessionHasErrors('effective_from');
        $this->post($action, [...$payload, 'effective_to' => '2026-12-02'])->assertSessionHasErrors('effective_to');
        $this->post($action, $payload)->assertRedirect($path);
        $assignment = EmployeeAttendanceLocationAssignment::query()->sole();
        $this->assertDatabaseHas('employee_change_events', ['employee_id' => $employee->id, 'event_type' => 'attendance_location_assigned']);
        $this->post($action, $payload)->assertSessionHasErrors('effective_from');
        $this->get($path)->assertInertia(fn (Assert $page) => $page->has('assignments', 1)
            ->where('assignments.0.location', $location->name)->where('assignments.0.archived', false));
        $otherEmployee = Employee::factory()->forTenant($tenant)->create();
        $this->delete("/portal/karyawan/{$tenant->id}/{$otherEmployee->id}/lokasi-tambahan/{$assignment->id}")->assertNotFound();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $this->actingAs($hr)->delete("{$action}/{$assignment->id}")->assertForbidden();
        $this->actingAs($owner)->withoutMiddleware(PreventRequestForgery::class);
        $this->app['env'] = 'production';
        try {
            $this->delete("{$action}/{$assignment->id}")->assertForbidden();
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertNull($assignment->fresh()->archived_at);
        $this->delete("{$action}/{$assignment->id}")->assertRedirect($path);
        $this->assertNotNull($assignment->fresh()->archived_at);
        $this->assertDatabaseHas('employee_change_events', ['employee_id' => $employee->id, 'event_type' => 'attendance_location_archived']);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('assignments.0.archived', true)
            ->where('assignments.0.archive_url', null));
    }

    public function test_profile_and_location_commands_enforce_tenant_role_and_environment(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create(['status' => 'active']);
        $foreignEmployee = Employee::factory()->forTenant($other)->create();
        $foreignLocation = WorkLocation::factory()->forTenant($other)->create();
        $path = "/portal/karyawan/{$tenant->id}/{$employee->id}/profil";
        $action = "/portal/karyawan/{$tenant->id}/{$employee->id}/lokasi-tambahan";
        $payload = ['work_location_id' => $foreignLocation->id, 'effective_from' => now()->addDay()->toDateString()];

        $this->get($path)->assertRedirect('/portal');
        $this->actingAs($hr)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canAssign', false)->where('assignUrl', null)->has('locations', 0));
        $this->post($action, $payload)->assertForbidden();
        $this->actingAs($owner)->get("/portal/karyawan/{$tenant->id}/{$foreignEmployee->id}/profil")->assertNotFound();
        $this->post($action, $payload)->assertNotFound();
        $this->post("/portal/karyawan/{$tenant->id}/{$foreignEmployee->id}/lokasi-tambahan", $payload)->assertNotFound();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->app['env'] = 'production';
        try {
            $this->get($path)->assertInertia(fn (Assert $page) => $page->where('isLocalEnvironment', false)->where('canAssign', false));
            $this->post($action, $payload)->assertForbidden();
        } finally {
            $this->app['env'] = 'testing';
        }
        $owner->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->get($path)->assertNotFound();
        $this->post($action, $payload)->assertNotFound();
    }

    public function test_owner_can_configure_default_attendance_in_the_portal(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2, 'longitude' => 106.8, 'geofence_radius_meters' => 100,
        ]);
        AttendanceLocationSetting::factory()->forWorkLocation($location)->create();
        $shift = AttendanceShift::factory()->forTenant($tenant)->create();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        for ($day = 1; $day <= 7; $day++) {
            DB::table('attendance_work_schedule_days')->insert([
                'tenant_id' => $tenant->id, 'work_schedule_id' => $schedule->id,
                'day_of_week' => $day, 'is_working_day' => $day <= 5,
                'shift_id' => $day <= 5 ? $shift->id : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $action = "/portal/pengaturan/{$tenant->id}/absensi-default";
        $this->actingAs($owner)->get('/portal/pengaturan')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page->where('canManageDefaults', true)
                ->where('defaultOverview.active', null)->has('defaultLocations', 1)->has('defaultSchedules', 1));
        $this->post($action, ['work_location_id' => $location->id, 'work_schedule_id' => $schedule->id])
            ->assertRedirect("/portal/pengaturan?tenant={$tenant->id}");
        $this->assertDatabaseHas('attendance_default_configurations', [
            'tenant_id' => $tenant->id, 'work_location_id' => $location->id, 'work_schedule_id' => $schedule->id,
            'created_by_user_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('attendance_configuration_events', ['tenant_id' => $tenant->id, 'actor_user_id' => $owner->id]);
        $this->get("/portal/pengaturan?tenant={$tenant->id}")->assertInertia(fn (Assert $page) => $page
            ->where('defaultOverview.active.location', $location->name)
            ->where('defaultOverview.active.schedule', $schedule->name));
        $this->post($action, ['work_location_id' => $location->id, 'work_schedule_id' => $schedule->id])->assertRedirect();
        $this->get("/portal/pengaturan?tenant={$tenant->id}")->assertInertia(fn (Assert $page) => $page
            ->where('defaultOverview.upcoming.location', $location->name));
    }

    public function test_default_settings_enforce_roles_and_tenant_isolation(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $foreignLocation = WorkLocation::factory()->forTenant($other)->create();
        $foreignSchedule = AttendanceWorkSchedule::factory()->forTenant($other)->create();
        $payload = ['work_location_id' => $foreignLocation->id, 'work_schedule_id' => $foreignSchedule->id];
        $action = "/portal/pengaturan/{$tenant->id}/absensi-default";
        $this->post($action, $payload)->assertRedirect('/portal');
        $this->actingAs($hr)->get('/portal/pengaturan')->assertInertia(fn (Assert $page) => $page
            ->where('canManageDefaults', false)->where('defaultOverview', null)->has('defaultLocations', 0));
        $this->post($action, $payload)->assertForbidden();
        $this->actingAs($owner)->post($action, $payload)->assertSessionHasErrors('work_location_id');
        $this->get("/portal/pengaturan?tenant={$other->id}")->assertNotFound();
        $this->post("/portal/pengaturan/{$other->id}/absensi-default", $payload)->assertNotFound();
        $this->assertDatabaseCount('attendance_default_configurations', 0);
        $owner->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->post($action, $payload)->assertNotFound();
    }

    public function test_owner_can_create_an_attendance_ready_location(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $path = "/portal/pengaturan/{$tenant->id}/lokasi-kerja";
        $payload = ['code' => 'office-1', 'name' => 'Kantor', 'address' => 'Alamat contoh',
            'latitude' => '-6.2146207', 'longitude' => '106.8184503', 'geofence_radius_meters' => 150, 'timezone' => 'Asia/Jakarta'];
        $this->actingAs($owner)->post($path, [...$payload, 'timezone' => 'Invalid/Timezone'])
            ->assertSessionHasErrors('timezone');
        $this->post($path, [...$payload, 'latitude' => 91])->assertSessionHasErrors('latitude');
        $this->post($path, [...$payload, 'geofence_radius_meters' => ''])->assertSessionHasErrors('geofence_radius_meters');
        $this->assertDatabaseCount('work_locations', 0);
        $this->post($path, $payload)->assertRedirect("/portal/pengaturan?tenant={$tenant->id}");
        $location = WorkLocation::query()->sole();
        $this->assertSame('OFFICE-1', $location->code);
        $this->assertSame($tenant->id, $location->tenant_id);
        $this->assertSame('-6.2146207', $location->latitude);
        $this->assertSame('106.8184503', $location->longitude);
        $this->assertSame(150, $location->geofence_radius_meters);
        $this->assertDatabaseHas('attendance_location_settings', ['tenant_id' => $tenant->id, 'work_location_id' => $location->id, 'timezone' => 'Asia/Jakarta']);
        $this->get("/portal/pengaturan?tenant={$tenant->id}")->assertInertia(fn (Assert $page) => $page
            ->has('defaultLocations', 1)->where('defaultLocations.0.id', $location->id));
        $this->post($path, $payload)->assertSessionHasErrors('code');
        $this->assertDatabaseCount('work_locations', 1);
        $this->assertDatabaseCount('attendance_location_settings', 1);
    }

    public function test_reverse_geocoding_is_authorized_validated_and_handles_provider_errors(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $path = "/portal/pengaturan/{$tenant->id}/lokasi-kerja/alamat";
        $coordinates = ['latitude' => -6.2, 'longitude' => 106.8];
        Http::preventStrayRequests();
        config(['services.overpass.geocoding_key' => null]);
        $this->actingAs($owner)->postJson($path, $coordinates)->assertStatus(503);
        config(['services.overpass.geocoding_key' => 'synthetic-key']);
        Http::fake(['api.overpass.ch/*' => Http::sequence()
            ->push(['features' => [['properties' => [
                'street' => 'Jalan Contoh', 'housenumber' => '10', 'city' => 'Jakarta', 'country' => 'Indonesia',
            ]]]])
            ->push(['features' => []])
            ->push(['error' => 'rate_limited'], 429)
            ->push(['unexpected' => true])]);
        $this->postJson($path, $coordinates)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('address', 'Jalan Contoh 10, Jakarta, Indonesia');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.overpass.ch/v1/geocode/reverse?lat=-6.2&lon=106.8&lang=en'
            && $request->hasHeader('X-API-Key', 'synthetic-key'));
        $this->postJson($path, ['latitude' => 100, 'longitude' => 0])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->actingAs($hr)->postJson($path, $coordinates)->assertForbidden();
        $this->actingAs($owner)->postJson("/portal/pengaturan/{$other->id}/lokasi-kerja/alamat", $coordinates)->assertNotFound();
        $this->postJson($path, $coordinates)->assertOk()->assertJsonPath('address', null);
        $this->postJson($path, $coordinates)->assertStatus(502);
        $this->postJson($path, $coordinates)->assertStatus(502);
    }

    public function test_location_creation_requires_owner_membership_in_the_selected_company(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant, ['role' => 'hr']);
        $payload = ['code' => 'TEST', 'name' => 'Test', 'latitude' => 0, 'longitude' => 0,
            'geofence_radius_meters' => 100, 'timezone' => 'Asia/Jakarta'];
        $path = "/portal/pengaturan/{$tenant->id}/lokasi-kerja";
        $this->post($path, $payload)->assertRedirect('/portal');
        $this->actingAs($hr)->post($path, $payload)->assertForbidden();
        $this->actingAs($owner)->post("/portal/pengaturan/{$other->id}/lokasi-kerja", $payload)->assertNotFound();
        $owner->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->post($path, $payload)->assertNotFound();
        $this->assertDatabaseCount('work_locations', 0);
    }

    public function test_reverse_geocoding_reports_connection_failure_without_exposing_provider_details(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant, ['role' => 'owner']);
        config(['services.overpass.geocoding_key' => 'synthetic-key']);
        Http::fake(fn () => Http::failedConnection('Synthetic provider error'));
        $this->actingAs($owner)->postJson("/portal/pengaturan/{$tenant->id}/lokasi-kerja/alamat", [
            'latitude' => -6.2, 'longitude' => 106.8,
        ])->assertStatus(502)->assertJsonPath('message', 'Layanan pencarian alamat tidak dapat dihubungi.')
            ->assertDontSee('synthetic-key')->assertDontSee('Synthetic provider error');
    }
}
