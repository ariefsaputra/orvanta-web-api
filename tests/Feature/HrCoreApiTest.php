<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmploymentContract;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HrCoreApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_hr_can_create_employees_without_granting_other_hr_core_access(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $department = Department::factory()->forTenant($tenant)->create();
        $payload = [
            'employee_number' => 'hr-1',
            'first_name' => 'Example',
            'email' => 'employee@example.test',
            'join_date' => '2026-01-02',
        ];

        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees', $payload + [
            'department_id' => $department->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('department_id');

        $created = $this->forTenant($hr, $tenant)->postJson('/api/v1/employees', $payload)
            ->assertCreated()->assertJsonPath('data.employee_number', 'HR-1');
        $this->assertDatabaseHas('employees', [
            'id' => $created->json('data.id'),
            'tenant_id' => $tenant->id,
            'employee_number' => 'HR-1',
        ]);
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('employee_number');
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['employee_number', 'first_name', 'join_date']);
        $this->forTenant($hr, $tenant)->getJson('/api/v1/employees')->assertOk();
        $this->forTenant($hr, $tenant)->getJson('/api/v1/employees/'.$created->json('data.id'))->assertOk();
        $this->forTenant($hr, $tenant)->patchJson('/api/v1/employees/'.$created->json('data.id'), [
            'first_name' => 'Changed',
        ])->assertForbidden();
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees/import')->assertForbidden();
        $this->forTenant($hr, $tenant)->postJson('/api/v1/attendance/employee-invitations', [
            'employee_id' => $created->json('data.id'),
        ])->assertForbidden();

        $this->forTenant($owner, $tenant)->postJson('/api/v1/employees', [
            ...$payload, 'employee_number' => 'OWNER-1', 'department_id' => $department->id,
        ])->assertCreated();
    }

    public function test_hr_employee_profile_reads_are_authorized_and_tenant_scoped(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create();
        $department = Department::factory()->forTenant($tenant)->create();
        $position = Position::factory()->forTenant($tenant)->create();
        $location = WorkLocation::factory()->forTenant($tenant)->create();
        $foreign = Tenant::factory()->create();
        $foreignEmployee = Employee::factory()->forTenant($foreign)->create();
        $foreignDepartment = Department::factory()->forTenant($foreign)->create();
        $paths = [
            '/api/v1/employees/'.$employee->id,
            '/api/v1/employees/'.$employee->id.'/assignments',
            '/api/v1/employees/'.$employee->id.'/contracts',
            '/api/v1/employees/'.$employee->id.'/documents',
            '/api/v1/departments/'.$department->id,
            '/api/v1/positions/'.$position->id,
            '/api/v1/work-locations/'.$location->id,
        ];
        foreach ([$owner, $hr] as $user) {
            foreach ($paths as $path) {
                $this->forTenant($user, $tenant)->getJson($path)->assertOk();
            }
            $this->forTenant($user, $tenant)->getJson($paths[0])->assertHeader('Cache-Control', 'no-store, private');
            $this->forTenant($user, $tenant)->getJson($paths[1])->assertHeader('Cache-Control', 'no-store, private');
            $this->forTenant($user, $tenant)->getJson($paths[2])->assertHeader('Cache-Control', 'no-store, private');
            $this->forTenant($user, $tenant)->getJson($paths[3])->assertHeader('Cache-Control', 'no-store, private');
        }
        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'employee']);
        foreach ([...$paths, '/api/v1/employees/'.$employee->id.'/photo'] as $path) {
            $this->forTenant($member, $tenant)->getJson($path)->assertForbidden();
        }
        foreach (['/api/v1/employees/'.$foreignEmployee->id, '/api/v1/employees/'.$foreignEmployee->id.'/assignments',
            '/api/v1/employees/'.$foreignEmployee->id.'/contracts', '/api/v1/employees/'.$foreignEmployee->id.'/documents',
            '/api/v1/employees/'.$foreignEmployee->id.'/photo', '/api/v1/departments/'.$foreignDepartment->id] as $path) {
            $this->forTenant($hr, $tenant)->getJson($path)->assertNotFound();
        }
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees/'.$employee->id.'/contracts', [])->assertForbidden();
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees/'.$employee->id.'/documents', [])->assertForbidden();
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees/'.$employee->id.'/assignments', [])->assertForbidden();
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->forTenant($hr, $tenant)->getJson($paths[0])->assertNotFound();
        $this->forTenant($hr, $tenant)->getJson($paths[2])->assertNotFound();
        $this->forTenant($hr, $tenant)->getJson($paths[3])->assertNotFound();
    }

    public function test_employee_list_is_authorized_and_scoped_for_owner_and_hr(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $employee = Employee::factory()->forTenant($tenant)->create([
            'employee_number' => 'FIND-1', 'first_name' => 'Ayu', 'address' => 'Private address',
        ]);
        Employee::factory()->forTenant($tenant)->create(['employee_number' => 'FIND-2']);
        $foreign = Tenant::factory()->create();
        Employee::factory()->forTenant($foreign)->create(['employee_number' => 'FIND-3']);

        $this->getJson('/api/v1/employees', ['X-Tenant-ID' => $tenant->id])->assertUnauthorized();
        foreach ([$owner, $hr] as $user) {
            $this->forTenant($user, $tenant)->getJson('/api/v1/employees?search=FIND&per_page=1&page=1')
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
                ->assertJsonPath('data.0.id', $employee->id)
                ->assertJsonPath('data.0.address', 'Private address');
            $this->forTenant($user, $tenant)->getJson('/api/v1/employees?search=FIND&per_page=1&page=2')
                ->assertOk()->assertJsonPath('data.0.employee_number', 'FIND-2');
        }
        foreach (['member', 'employee'] as $role) {
            $user = User::factory()->create();
            $user->tenants()->attach($tenant->id, ['role' => $role]);
            $this->forTenant($user, $tenant)->getJson('/api/v1/employees')->assertForbidden();
        }
        $unverified = User::factory()->unverified()->create();
        $unverified->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($unverified, $tenant)->getJson('/api/v1/employees')->assertForbidden();
        $disabled = User::factory()->create(['account_status' => User::ACCOUNT_STATUS_DISABLED]);
        $disabled->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($disabled, $tenant)->getJson('/api/v1/employees')->assertUnauthorized();
        $this->forTenant($hr, $foreign)->getJson('/api/v1/employees')->assertNotFound();
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->forTenant($hr, $tenant)->getJson('/api/v1/employees')->assertNotFound();
    }

    public function test_employee_creation_rejects_other_roles_and_foreign_or_revoked_memberships(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $payload = ['employee_number' => 'E-1', 'first_name' => 'Example', 'join_date' => '2026-01-02'];
        foreach (['member', 'employee'] as $role) {
            $user = User::factory()->create();
            $user->tenants()->attach($tenant->id, ['role' => $role]);
            $this->forTenant($user, $tenant)->postJson('/api/v1/employees', $payload)->assertForbidden();
        }
        $unverified = User::factory()->unverified()->create();
        $unverified->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($unverified, $tenant)->postJson('/api/v1/employees', $payload)->assertForbidden();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $foreignTenant = Tenant::factory()->create();
        $this->forTenant($hr, $foreignTenant)->postJson('/api/v1/employees', $payload)->assertNotFound();
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees', $payload)->assertNotFound();
        $this->assertDatabaseMissing('employees', ['tenant_id' => $tenant->id, 'employee_number' => 'E-1']);
    }

    public function test_organization_lists_allow_hr_read_only_and_remain_tenant_scoped(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'employee']);
        $foreign = Tenant::factory()->create();
        $department = Department::factory()->forTenant($tenant)->create(['name' => 'Local Department']);
        $position = Position::factory()->forTenant($tenant)->create(['name' => 'Local Position']);
        Department::factory()->forTenant($foreign)->create(['name' => 'Foreign Department']);
        Position::factory()->forTenant($foreign)->create(['name' => 'Foreign Position']);

        $this->getJson('/api/v1/departments', ['X-Tenant-ID' => $tenant->id])->assertUnauthorized();
        $this->getJson('/api/v1/positions', ['X-Tenant-ID' => $tenant->id])->assertUnauthorized();
        foreach (['departments' => $department, 'positions' => $position] as $path => $record) {
            $url = '/api/v1/'.$path;
            foreach ([$owner, $hr] as $user) {
                $this->forTenant($user, $tenant)->getJson($url.'?search=Local&per_page=1')
                    ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $record->id);
            }
            $this->forTenant($member, $tenant)->getJson($url)->assertForbidden();
            $this->forTenant($hr, $tenant)->postJson($url, [])->assertForbidden();
            $this->forTenant($hr, $tenant)->patchJson($url.'/'.$record->id, [])->assertForbidden();
            $this->forTenant($hr, $foreign)->getJson($url)->assertNotFound();
        }
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->forTenant($hr, $tenant)->getJson('/api/v1/departments')->assertNotFound();
        $this->forTenant($hr, $tenant)->getJson('/api/v1/positions')->assertNotFound();
    }

    public function test_hr_can_read_company_profile_and_attendance_settings_without_update_permission(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'employee']);
        $foreign = Tenant::factory()->create();
        foreach (['/api/v1/company-profile', '/api/v1/attendance/settings'] as $url) {
            foreach ([$owner, $hr] as $user) {
                $this->forTenant($user, $tenant)->getJson($url)->assertOk();
            }
            $this->forTenant($member, $tenant)->getJson($url)->assertForbidden();
            $this->forTenant($hr, $tenant)->putJson($url, [])->assertForbidden();
            $this->forTenant($hr, $foreign)->getJson($url)->assertNotFound();
        }
        $this->assertDatabaseHas('company_profiles', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('attendance_policies', ['tenant_id' => $tenant->id]);
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->forTenant($hr, $tenant)->getJson('/api/v1/company-profile')->assertNotFound();
        $this->forTenant($hr, $tenant)->getJson('/api/v1/attendance/settings')->assertNotFound();
    }

    public function test_owner_can_manage_company_profile_and_departments(): void
    {
        [$owner, $tenant] = $this->createOwner();

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/company-profile')
            ->assertOk()
            ->assertJsonPath('data.company_name', $tenant->name);

        $this->forTenant($owner, $tenant)
            ->putJson('/api/v1/company-profile', [
                'company_name' => 'Orvanta Indonesia',
                'legal_name' => 'PT Orvanta Indonesia',
                'timezone' => 'Asia/Jakarta',
            ])
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Orvanta Indonesia')
            ->assertJsonPath('data.legal_name', 'PT Orvanta Indonesia');

        [$otherOwner, $otherTenant] = $this->createOwner();
        $this->forTenant($otherOwner, $otherTenant)
            ->getJson('/api/v1/company-profile')
            ->assertOk()
            ->assertJsonPath('data.company_name', $otherTenant->name);
        $this->forTenant($owner, $otherTenant)
            ->getJson('/api/v1/company-profile')
            ->assertNotFound();
        $this->forTenant($owner, $otherTenant)
            ->putJson('/api/v1/company-profile', ['company_name' => 'Unauthorized change'])
            ->assertNotFound();
        $this->forTenant($otherOwner, $otherTenant)
            ->getJson('/api/v1/company-profile')
            ->assertJsonPath('data.company_name', $otherTenant->name);

        $department = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/departments', ['code' => 'hr', 'name' => 'Human Resources'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'HR');

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/departments')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/departments/'.$department->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.name', 'Human Resources');
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/departments/'.$department->json('data.id'), ['name' => 'People'])
            ->assertOk()
            ->assertJsonPath('data.name', 'People');
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/departments/'.$department->json('data.id'), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/departments', ['code' => 'HR', 'name' => 'Duplicate'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_department_hierarchy_rejects_cycles_and_foreign_parents(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $root = Department::factory()->forTenant($tenant)->create();
        $child = Department::factory()->forTenant($tenant)->create(['parent_id' => $root->id]);
        $foreignTenant = Tenant::factory()->create();
        $foreignParent = Department::factory()->forTenant($foreignTenant)->create();

        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/departments/'.$root->id, ['parent_id' => $child->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/departments', [
                'code' => 'FOREIGN',
                'name' => 'Foreign parent',
                'parent_id' => $foreignParent->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');
    }

    public function test_member_cannot_access_hr_core_and_tenant_resources_are_isolated(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'member']);
        $foreignTenant = Tenant::factory()->create();
        $foreignDepartment = Department::factory()->forTenant($foreignTenant)->create();
        $foreignEmployee = Employee::factory()->forTenant($foreignTenant)->create();

        $this->forTenant($member, $tenant)
            ->getJson('/api/v1/departments')
            ->assertForbidden();

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/departments/'.$foreignDepartment->id)
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/departments/'.$foreignDepartment->id, ['name' => 'Changed'])
            ->assertNotFound();
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$foreignEmployee->id)
            ->assertNotFound();
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/employees/'.$foreignEmployee->id, ['first_name' => 'Changed'])
            ->assertNotFound();
        $this->forTenant($owner, $tenant)
            ->deleteJson('/api/v1/employees/'.$foreignEmployee->id)
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/positions', [
                'code' => 'POS-1',
                'name' => 'Foreign department position',
                'department_id' => $foreignDepartment->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }

    public function test_position_and_work_location_validation_and_crud(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $department = Department::factory()->forTenant($tenant)->create();

        $position = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/positions', [
                'code' => 'ENG',
                'name' => 'Engineer',
                'department_id' => $department->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.department_id', $department->id);
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/positions/'.$position->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.name', 'Engineer');
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/positions/'.$position->json('data.id'), ['name' => 'Senior Engineer'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Senior Engineer');
        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/positions', ['code' => 'ENG', 'name' => 'Duplicate'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $location = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/work-locations', [
                'code' => 'HQ',
                'name' => 'Head Office',
                'latitude' => 91,
                'longitude' => 106,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');

        $location = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/work-locations', [
                'code' => 'HQ',
                'name' => 'Head Office',
                'latitude' => -6.2,
                'longitude' => 106.8,
                'geofence_radius_meters' => 500,
            ])
            ->assertCreated()
            ->assertJsonPath('data.geofence_radius_meters', 500);
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/work-locations/'.$location->json('data.id'))
            ->assertOk();
        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/work-locations', [
                'code' => 'BAD-RADIUS',
                'name' => 'Invalid radius',
                'geofence_radius_meters' => 0,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('geofence_radius_meters');

        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/positions/'.$position->json('data.id'), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/work-locations/'.$location->json('data.id'), ['name' => 'Updated Office'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Office');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/work-locations?search=Updated')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $foreignTenant = Tenant::factory()->create();
        $foreignLocation = WorkLocation::factory()->forTenant($foreignTenant)->create();
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/work-locations/'.$foreignLocation->id)
            ->assertNotFound();
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/work-locations/'.$foreignLocation->id, ['name' => 'Changed'])
            ->assertNotFound();
    }

    public function test_employee_lifecycle_assignment_history_and_reporting_cycle_validation(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $department = Department::factory()->forTenant($tenant)->create();
        $position = Position::factory()->forTenant($tenant)->create(['department_id' => $department->id]);
        $location = WorkLocation::factory()->forTenant($tenant)->create();
        $base = $this->forTenant($owner, $tenant);

        $manager = $base->postJson('/api/v1/employees', [
            'employee_number' => 'MGR-1',
            'first_name' => 'Manager',
            'last_name' => 'One',
            'join_date' => today()->toDateString(),
        ])->assertCreated();
        $initialUserCount = User::query()->count();

        $employee = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees', [
                'employee_number' => 'EMP-1',
                'first_name' => 'Employee',
                'last_name' => 'One',
                'join_date' => today()->toDateString(),
                'department_id' => $department->id,
                'position_id' => $position->id,
                'work_location_id' => $location->id,
                'manager_employee_id' => $manager->json('data.id'),
            ])
            ->assertCreated()
            ->assertJsonPath('data.current_assignment.department_id', $department->id);
        $this->assertSame($initialUserCount, User::query()->count());

        $nextDepartment = Department::factory()->forTenant($tenant)->create();
        $nextPosition = Position::factory()->forTenant($tenant)->create([
            'department_id' => $nextDepartment->id,
        ]);
        $nextLocation = WorkLocation::factory()->forTenant($tenant)->create();
        $nextManager = Employee::factory()->forTenant($tenant)->create([
            'employee_number' => 'MGR-2',
            'join_date' => today(),
        ]);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$manager->json('data.id').'/assignments', [
                'manager_employee_id' => $employee->json('data.id'),
                'effective_from' => today()->addDay()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manager_employee_id');

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$employee->json('data.id').'/assignments', [
                'department_id' => $nextDepartment->id,
                'position_id' => $nextPosition->id,
                'work_location_id' => $nextLocation->id,
                'manager_employee_id' => $nextManager->id,
                'effective_from' => today()->addDay()->toDateString(),
            ])
            ->assertCreated();

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$employee->json('data.id').'/assignments')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.department_id', $nextDepartment->id)
            ->assertJsonPath('data.0.position_id', $nextPosition->id)
            ->assertJsonPath('data.0.work_location_id', $nextLocation->id)
            ->assertJsonPath('data.1.department_id', $department->id)
            ->assertJsonPath('data.1.position_id', $position->id)
            ->assertJsonPath('data.1.work_location_id', $location->id);
        $this->assertTrue(DB::table('employee_assignments')
            ->where('employee_id', $employee->json('data.id'))
            ->whereDate('effective_to', today()->toDateString())
            ->exists());
        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$employee->json('data.id').'/assignments', [
                'effective_from' => today()->addDay()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('effective_from');

        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/employees/'.$employee->json('data.id').'/status', ['status' => 'resigned'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resigned');

        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/employees/'.$employee->json('data.id').'/status', ['status' => 'active'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->forTenant($owner, $tenant)
            ->deleteJson('/api/v1/employees/'.$employee->json('data.id'))
            ->assertNoContent();

        $this->assertSoftDeleted('employees', ['id' => $employee->json('data.id')]);
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/employees/'.$employee->json('data.id').'/status', ['status' => 'active'])
            ->assertNotFound();
    }

    public function test_employee_number_and_relationships_are_tenant_scoped(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $foreignTenant = Tenant::factory()->create();
        $foreignManager = Employee::factory()->forTenant($foreignTenant)->create();
        Employee::factory()->forTenant($tenant)->create(['employee_number' => 'DUP-1']);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees', [
                'employee_number' => 'DUP-1',
                'first_name' => 'Duplicate',
                'join_date' => today()->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_number');

        $employee = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees', [
                'employee_number' => 'EMP-2',
                'first_name' => 'Valid',
                'join_date' => today()->toDateString(),
            ])
            ->assertCreated();
        $this->forTenant($owner, $tenant)
            ->patchJson('/api/v1/employees/'.$employee->json('data.id'), ['first_name' => 'Updated'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Updated');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees?search=Updated')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees', [
                'employee_number' => 'EMP-3',
                'first_name' => 'Cross tenant manager',
                'join_date' => today()->toDateString(),
                'tenant_id' => $foreignTenant->id,
                'manager_employee_id' => $foreignManager->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manager_employee_id');

        $this->assertDatabaseMissing('employees', ['tenant_id' => $foreignTenant->id, 'employee_number' => 'EMP-3']);
    }

    public function test_contract_history_rejects_overlapping_dates_and_preserves_prior_records(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $base = '/api/v1/employees/'.$employee->id.'/contracts';

        $contract = $this->forTenant($owner, $tenant)
            ->postJson($base, [
                'contract_number' => 'C-1',
                'contract_type' => 'fixed_term',
                'start_date' => today()->toDateString(),
                'end_date' => today()->addMonths(6)->toDateString(),
            ])
            ->assertCreated();
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($hr, $tenant)->getJson($base)
            ->assertOk()->assertJsonPath('data.0.contract_number', 'C-1');
        $this->forTenant($hr, $tenant)->getJson($base.'/'.$contract->json('data.id'))->assertForbidden();
        $this->forTenant($hr, $tenant)->patchJson($base.'/'.$contract->json('data.id'), ['status' => 'completed'])->assertForbidden();

        $this->forTenant($owner, $tenant)
            ->postJson($base, [
                'contract_number' => 'C-2',
                'contract_type' => 'probation',
                'start_date' => today()->addMonths(3)->toDateString(),
                'end_date' => today()->addMonths(9)->toDateString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');

        $this->forTenant($owner, $tenant)
            ->postJson($base, [
                'contract_number' => 'C-2',
                'contract_type' => 'fixed_term',
                'start_date' => today()->addMonths(6)->addDay()->toDateString(),
                'end_date' => today()->addYear()->toDateString(),
            ])
            ->assertCreated();

        $this->forTenant($owner, $tenant)
            ->patchJson($base.'/'.$contract->json('data.id'), [
                'status' => 'completed',
                'notes' => 'Completed fixed term',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.notes', 'Completed fixed term');
        $this->forTenant($owner, $tenant)
            ->getJson($base)
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->forTenant($owner, $tenant)
            ->getJson($base.'/'.$contract->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.contract_number', 'C-1');

        $this->assertDatabaseCount('employment_contracts', 2);
        $this->assertDatabaseHas('employee_change_events', [
            'employee_id' => $employee->id,
            'event_type' => 'contract_updated',
        ]);
        [$foreignOwner, $foreignTenant] = $this->createOwner();
        $this->forTenant($foreignOwner, $foreignTenant)
            ->getJson($base.'/'.$contract->json('data.id'))
            ->assertNotFound();
    }

    public function test_employee_documents_are_private_and_scoped_to_the_employee_and_tenant(): void
    {
        Storage::fake('hr-private');
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();

        $document = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$employee->id.'/documents', [
                'document_type' => 'supporting',
                'title' => 'Certificate',
                'file' => UploadedFile::fake()->create('certificate.pdf', 10, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonMissingPath('data.storage_path');

        $documentId = $document->json('data.id');
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($hr, $tenant)->getJson('/api/v1/employees/'.$employee->id.'/documents')
            ->assertOk()->assertJsonPath('data.0.title', 'Certificate')->assertJsonMissingPath('data.0.storage_path');
        $this->forTenant($hr, $tenant)->getJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId)->assertForbidden();
        $this->forTenant($hr, $tenant)->get('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/download')->assertForbidden();
        $this->forTenant($hr, $tenant)->postJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/archive')->assertForbidden();
        $this->assertDatabaseHas('employee_documents', ['id' => $documentId]);
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$employee->id.'/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId)
            ->assertOk();

        $this->forTenant($owner, $tenant)
            ->get('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/download')
            ->assertOk();

        $member = User::factory()->create();
        $member->tenants()->attach($tenant->id, ['role' => 'member']);
        $this->forTenant($member, $tenant)
            ->getJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/download')
            ->assertForbidden();

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$employee->id.'/documents', [
                'document_type' => 'supporting',
                'title' => 'Executable',
                'file' => UploadedFile::fake()->create('payload.exe', 10, 'application/pdf'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $otherTenant = Tenant::factory()->create();
        $otherOwner = User::factory()->create();
        $otherOwner->tenants()->attach($otherTenant->id, ['role' => 'owner']);
        $this->forTenant($otherOwner, $otherTenant)
            ->getJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/download')
            ->assertNotFound();

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/archive')
            ->assertNoContent();
        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId)
            ->assertNotFound();
    }

    public function test_employee_archive_requires_terminal_status_and_no_active_contract(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $base = '/api/v1/employees/'.$employee->id;

        $this->forTenant($owner, $tenant)
            ->deleteJson($base)
            ->assertUnprocessable();

        $this->forTenant($owner, $tenant)
            ->postJson($base.'/contracts', [
                'contract_number' => 'ACTIVE-1',
                'contract_type' => 'permanent',
                'start_date' => today()->toDateString(),
            ])
            ->assertCreated();
        $this->forTenant($owner, $tenant)
            ->patchJson($base.'/status', ['status' => 'terminated'])
            ->assertOk();
        $this->forTenant($owner, $tenant)
            ->deleteJson($base)
            ->assertUnprocessable();

        $contract = EmploymentContract::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->forTenant($owner, $tenant)
            ->patchJson($base.'/contracts/'.$contract->id, ['status' => 'terminated'])
            ->assertOk();
        $this->forTenant($owner, $tenant)
            ->deleteJson($base)
            ->assertNoContent();
    }

    public function test_import_rejects_reporting_cycles_without_creating_any_employees(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $csv = "employee_number,first_name,last_name,join_date,manager_employee_number\nEMP-A,Alice,One,2026-01-01,EMP-B\nEMP-B,Bob,Two,2026-01-01,EMP-A\n";

        $response = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->createWithContent('cycle.csv', $csv),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('summary.created', 0);

        $this->assertSame(2, count($response->json('errors.rows')));
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_unverified_owner_cannot_access_hr_core(): void
    {
        $user = User::factory()->unverified()->create();
        $tenant = Tenant::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'owner']);

        $this->forTenant($user, $tenant)
            ->getJson('/api/v1/departments')
            ->assertForbidden();
    }

    public function test_csv_import_is_atomic_and_returns_row_errors(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $csv = "employee_number,first_name,last_name,join_date\nEMP-1,Jane,Doe,2026-01-01\nEMP-1,John,Doe,2026-01-02\n";

        $response = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rows.3.0', 'The employee number is duplicated in this file.')
            ->assertJsonPath('summary.created', 0);

        $this->assertDatabaseCount('employees', 0);
        $this->assertSame(2, $response->json('summary.rows_seen'));

        $this->forTenant($owner, $tenant)
            ->get('/api/v1/employees/import/template')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->createWithContent(
                    'valid.csv',
                    "employee_number,first_name,last_name,join_date\nEMP-2,Jane,Doe,2026-01-01\nEMP-3,John,Doe,2026-01-02\n",
                ),
            ])
            ->assertCreated()
            ->assertJsonPath('summary.created', 2);
    }

    public function test_employee_photo_is_private_and_company_logo_is_owner_authorized(): void
    {
        Storage::fake('hr-private');
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();

        $this->forTenant($owner, $tenant)
            ->post('/api/v1/employees/'.$employee->id.'/photo', [
                'file' => UploadedFile::fake()->create('photo.png', 10, 'image/png'),
            ])
            ->assertOk()
            ->assertJsonMissingPath('data.profile_photo_path')
            ->assertJsonPath('data.has_profile_photo', true);

        $oldPhotoPath = DB::table('employees')->where('id', $employee->id)->value('profile_photo_path');
        Storage::disk('hr-private')->assertExists($oldPhotoPath);
        $this->forTenant($owner, $tenant)
            ->post('/api/v1/employees/'.$employee->id.'/photo', [
                'file' => UploadedFile::fake()->create('replacement.png', 10, 'image/png'),
            ])
            ->assertOk();
        $newPhotoPath = DB::table('employees')->where('id', $employee->id)->value('profile_photo_path');
        $this->assertNotSame($oldPhotoPath, $newPhotoPath);
        Storage::disk('hr-private')->assertMissing($oldPhotoPath);
        Storage::disk('hr-private')->assertExists($newPhotoPath);
        $this->forTenant($owner, $tenant)
            ->get('/api/v1/employees/'.$employee->id.'/photo')
            ->assertOk()
            ->assertHeader('cache-control', 'no-store, private');
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->forTenant($hr, $tenant)
            ->get('/api/v1/employees/'.$employee->id.'/photo')
            ->assertOk()->assertHeader('cache-control', 'no-store, private');

        $this->forTenant($owner, $tenant)
            ->post('/api/v1/company-profile/logo', [
                'file' => UploadedFile::fake()->create('logo.png', 10, 'image/png'),
            ])
            ->assertOk()
            ->assertJsonPath('data.has_logo', true);

        $oldLogoPath = DB::table('company_profiles')->where('tenant_id', $tenant->id)->value('logo_path');
        Storage::disk('hr-private')->assertExists($oldLogoPath);
        $this->forTenant($owner, $tenant)
            ->post('/api/v1/company-profile/logo', [
                'file' => UploadedFile::fake()->create('replacement.png', 10, 'image/png'),
            ])
            ->assertOk();
        $newLogoPath = DB::table('company_profiles')->where('tenant_id', $tenant->id)->value('logo_path');
        $this->assertNotSame($oldLogoPath, $newLogoPath);
        Storage::disk('hr-private')->assertMissing($oldLogoPath);
        Storage::disk('hr-private')->assertExists($newLogoPath);
        $this->forTenant($owner, $tenant)
            ->get('/api/v1/company-profile/logo')
            ->assertOk();

        $this->forTenant($owner, $tenant)
            ->deleteJson('/api/v1/company-profile/logo')
            ->assertOk()
            ->assertJsonPath('data.has_logo', false);
    }

    public function test_csv_import_rejects_foreign_references_limits_and_oversized_files_atomically(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $invalidReferences = $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->createWithContent(
                    'invalid-references.csv',
                    "employee_number,first_name,last_name,join_date,department_code,position_code,work_location_code\nEMP-1,Jane,Doe,2026-01-01,MISSING-DEPT,MISSING-POS,MISSING-LOC\n",
                ),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('summary.created', 0);

        $this->assertCount(3, $invalidReferences->json('errors.rows.2'));
        $this->assertDatabaseCount('employees', 0);

        $rows = [];
        for ($number = 1; $number <= 501; $number++) {
            $rows[] = 'EMP-'.$number.',Jane,Doe,2026-01-01';
        }
        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->createWithContent(
                    'too-many-rows.csv',
                    "employee_number,first_name,last_name,join_date\n".implode("\n", $rows)."\n",
                ),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rows.502.0', 'The CSV may contain no more than 500 data rows.')
            ->assertJsonPath('summary.created', 0);
        $this->assertDatabaseCount('employees', 0);

        $this->forTenant($owner, $tenant)
            ->postJson('/api/v1/employees/import', [
                'file' => UploadedFile::fake()->create('too-large.csv', 5121, 'text/csv'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_database_composite_foreign_keys_reject_cross_tenant_assignment(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $foreignTenant = Tenant::factory()->create();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $foreignDepartment = Department::factory()->forTenant($foreignTenant)->create();

        try {
            EmployeeAssignment::query()->create([
                'tenant_id' => $tenant->id,
                'employee_id' => $employee->id,
                'department_id' => $foreignDepartment->id,
                'effective_from' => today()->toDateString(),
            ]);
            $this->fail('A cross-tenant assignment should violate its composite foreign key.');
        } catch (QueryException) {
            $this->assertDatabaseCount('employee_assignments', 0);
        }
    }

    public function test_employee_resource_does_not_expose_tenant_or_storage_identifiers(): void
    {
        [$owner, $tenant] = $this->createOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();

        $this->forTenant($owner, $tenant)
            ->getJson('/api/v1/employees/'.$employee->id)
            ->assertOk()
            ->assertJsonMissingPath('data.tenant_id')
            ->assertJsonMissingPath('data.profile_photo_path')
            ->assertJsonPath('data.employee_number', $employee->employee_number);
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
}
