<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestEvent;
use App\Models\OperationalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OperationalNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LeaveApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_hr_can_read_leave_with_employee_identity_but_hr_cannot_decide(): void
    {
        $f = $this->createFixture();
        $foreign = $this->createFixture();
        $hr = $this->createMember($f['tenant'], 'hr');
        $type = $this->createLeaveType($f['owner'], $f['tenant']);
        $this->setWorkflow($f['owner'], $f['tenant'], [$f['owner']->id]);
        $id = $this->submitRequest($f, $type, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $employee = $f['employee'];
        $employee->delete();
        foreach ([$f['owner'], $hr] as $user) {
            $this->asOwner($user, $f['tenant'])->getJson('/api/v1/leave/requests')
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.employee.id', $employee->id)
                ->assertJsonPath('data.0.employee.employee_number', $employee->employee_number);
            $this->asOwner($user, $f['tenant'])->getJson("/api/v1/leave/requests/{$id}")
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.employee.id', $employee->id);
        }
        $this->asEmployee($f['employee_user'], $f['tenant'])->getJson('/api/v1/leave/requests')->assertForbidden();
        $this->asOwner($foreign['owner'], $foreign['tenant'])->getJson("/api/v1/leave/requests/{$id}")->assertNotFound();
        $this->asOwner($hr, $foreign['tenant'])->getJson('/api/v1/leave/requests')->assertNotFound();
        $this->asOwner($hr, $f['tenant'])->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertForbidden();
        $hr->tenants()->updateExistingPivot($f['tenant']->id, ['status' => 'revoked']);
        $this->asOwner($hr, $f['tenant'])->getJson('/api/v1/leave/requests')->assertNotFound();
    }

    public function test_leave_notifications_follow_current_approver_and_final_decision(): void
    {
        $f = $this->createFixture();
        CompanyProfile::factory()->forTenant($f['tenant'])->create();
        $type = $this->createLeaveType($f['owner'], $f['tenant']);
        $this->setWorkflow($f['owner'], $f['tenant'], [$f['owner']->id, $f['second_owner']->id]);
        $id = $this->submitRequest($f, $type, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $this->assertDatabaseHas('operational_notifications', [
            'tenant_id' => $f['tenant']->id, 'recipient_user_id' => $f['owner']->id,
            'event_type' => 'leave_approval_needed', 'subject_id' => $id, 'email_status' => 'queued',
        ]);
        $this->asOwner($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])->assertOk();
        $stale = OperationalNotification::query()->where('subject_id', $id)->where('recipient_user_id', $f['owner']->id)->sole();
        app(OperationalNotificationService::class)->deliverEmail($stale->id);
        $this->assertSame('approval_no_longer_current', $stale->refresh()->email_error_code);
        $this->assertDatabaseHas('operational_notifications', [
            'recipient_user_id' => $f['second_owner']->id, 'event_type' => 'leave_approval_needed', 'subject_id' => $id,
        ]);
        $this->asOwner($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$id}/steps/2/reassignment", [
            'expected_approver_user_id' => $f['second_owner']->id, 'approver_user_id' => $f['third_owner']->id,
        ])->assertOk();
        $this->assertDatabaseHas('operational_notifications', [
            'recipient_user_id' => $f['third_owner']->id, 'event_type' => 'leave_approval_needed', 'subject_id' => $id,
        ]);
        $this->asOwner($f['third_owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'reject', 'reason' => 'No'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $event = OperationalNotification::query()->where('event_type', 'leave_decided')->sole();
        $this->assertSame($f['employee_user']->id, $event->recipient_user_id);
        $this->assertSame(['status' => 'rejected'], $event->details);
        $this->assertSame(4, DB::table('jobs')->where('queue', 'email-outbox')->count());
    }

    public function test_notification_failure_rolls_back_leave_submission_and_queue(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }

        $f = $this->createFixture();
        $type = $this->createLeaveType($f['owner'], $f['tenant']);
        $this->setWorkflow($f['owner'], $f['tenant'], [$f['owner']->id]);
        DB::unprepared("CREATE TRIGGER reject_op_notification BEFORE INSERT ON operational_notifications BEGIN SELECT RAISE(ABORT, 'notification failure'); END");
        try {
            $this->submitRequest($f, $type, '2026-12-01', '2026-12-02')->assertStatus(500);
            $this->assertDatabaseCount('leave_requests', 0);
            $this->assertDatabaseCount('operational_notifications', 0);
            $this->assertSame(0, DB::table('jobs')->where('queue', 'email-outbox')->count());
        } finally {
            DB::unprepared('DROP TRIGGER reject_op_notification');
        }
    }

    public function test_queue_failure_rolls_back_leave_submission_and_notification(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }
        $f = $this->createFixture();
        $type = $this->createLeaveType($f['owner'], $f['tenant']);
        $this->setWorkflow($f['owner'], $f['tenant'], [$f['owner']->id]);
        DB::unprepared("CREATE TRIGGER reject_notification_job BEFORE INSERT ON jobs BEGIN SELECT RAISE(ABORT, 'queue failure'); END");
        try {
            $this->submitRequest($f, $type, '2026-12-01', '2026-12-02')->assertStatus(500);
            $this->assertDatabaseCount('leave_requests', 0);
            $this->assertDatabaseCount('operational_notifications', 0);
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            DB::unprepared('DROP TRIGGER reject_notification_job');
        }
    }

    public function test_owner_can_reassign_pending_step_without_changing_snapshot_or_approval_history(): void
    {
        $fixture = $this->createFixture();
        $type = $this->createLeaveType($fixture['owner'], $fixture['tenant']);
        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [$fixture['owner']->id, $fixture['second_owner']->id]);
        $id = $this->submitRequest($fixture, $type, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertOk();
        $before = LeaveRequest::query()->with('approvalSteps')->findOrFail($id);
        $snapshot = $before->workflow_snapshot;
        $priorStep = $before->approvalSteps->first()->getAttributes();
        $url = "/api/v1/leave/requests/{$id}/steps/2/reassignment";
        $payload = [
            'expected_approver_user_id' => $fixture['second_owner']->id,
            'approver_user_id' => $fixture['third_owner']->id,
        ];

        $this->asOwner($fixture['owner'], $fixture['tenant'])->postJson($url, $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.approval_steps.1.approver_user_id', $fixture['third_owner']->id);
        $after = LeaveRequest::query()->with('approvalSteps')->findOrFail($id);
        $this->assertSame($snapshot, $after->workflow_snapshot);
        $this->assertSame($priorStep, $after->approvalSteps->first()->getAttributes());
        $event = LeaveRequestEvent::query()->where('leave_request_id', $id)->where('event_type', 'approver_reassigned')->sole();
        $this->assertSame($fixture['owner']->id, $event->actor_user_id);
        $this->assertEquals([
            'step_order' => 2,
            'previous_approver_user_id' => $fixture['second_owner']->id,
            'new_approver_user_id' => $fixture['third_owner']->id,
        ], $event->payload);

        $this->asOwner($fixture['owner'], $fixture['tenant'])->postJson($url, $payload)
            ->assertConflict()->assertJsonPath('code', 'APPROVER_CHANGED');
        $this->assertSame(1, LeaveRequestEvent::query()->where('leave_request_id', $id)->where('event_type', 'approver_reassigned')->count());
        $this->asOwner($fixture['second_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])->assertForbidden();
        $this->asOwner($fixture['third_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_reassignment_enforces_tenant_eligibility_and_pending_steps(): void
    {
        $fixture = $this->createFixture();
        $foreign = $this->createFixture();
        $type = $this->createLeaveType($fixture['owner'], $fixture['tenant']);
        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [$fixture['owner']->id, $fixture['second_owner']->id]);
        $id = $this->submitRequest($fixture, $type, '2026-12-04', '2026-12-04')->assertCreated()->json('data.id');
        $url = "/api/v1/leave/requests/{$id}/steps/2/reassignment";
        $payload = ['expected_approver_user_id' => $fixture['second_owner']->id, 'approver_user_id' => $fixture['third_owner']->id];

        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])->postJson($url, $payload)->assertForbidden();
        $this->asOwner($foreign['owner'], $foreign['tenant'])->postJson($url, [
            'expected_approver_user_id' => $foreign['owner']->id,
            'approver_user_id' => $foreign['second_owner']->id,
        ])->assertNotFound();
        $this->asOwner($fixture['owner'], $fixture['tenant'])->postJson($url, [
            'expected_approver_user_id' => $fixture['second_owner']->id,
            'approver_user_id' => $foreign['owner']->id,
        ])->assertUnprocessable()->assertJsonPath('code', 'INVALID_APPROVER');

        $fixture['third_owner']->forceFill(['account_status' => 'disabled'])->save();
        $this->asOwner($fixture['owner'], $fixture['tenant'])->postJson($url, $payload)
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_APPROVER');
        $fixture['third_owner']->forceFill(['account_status' => 'active'])->save();
        DB::table('tenant_memberships')->where('tenant_id', $fixture['tenant']->id)
            ->where('user_id', $fixture['third_owner']->id)->update(['status' => 'revoked']);
        $this->asOwner($fixture['owner'], $fixture['tenant'])->postJson($url, $payload)
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_APPROVER');

        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])->assertOk();
        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/steps/1/reassignment", [
                'expected_approver_user_id' => $fixture['owner']->id,
                'approver_user_id' => $fixture['second_owner']->id,
            ])->assertConflict()->assertJsonPath('code', 'APPROVAL_STEP_NOT_PENDING');
        $fixture['second_owner']->forceFill(['account_status' => 'disabled'])->save();
        $this->asOwner($fixture['second_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])->assertUnauthorized();
        $fixture['second_owner']->forceFill(['account_status' => 'active'])->save();
        DB::table('tenant_memberships')->where('tenant_id', $fixture['tenant']->id)
            ->where('user_id', $fixture['second_owner']->id)->update(['status' => 'revoked']);
        $this->asOwner($fixture['second_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$id}/decision", ['decision' => 'approve'])->assertNotFound();
        $this->assertSame('pending', LeaveRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, LeaveRequestEvent::query()->where('leave_request_id', $id)->where('event_type', 'approver_reassigned')->count());
    }

    public function test_employee_request_uses_sequential_workflow_snapshot(): void
    {
        $fixture = $this->createFixture();
        $leaveTypeId = $this->createLeaveType($fixture['owner'], $fixture['tenant']);
        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [
            $fixture['owner']->id,
            $fixture['second_owner']->id,
        ]);

        $request = $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson('/api/v1/leave/me/requests', [
                'leave_type_id' => $leaveTypeId,
                'start_date' => '2026-12-01',
                'end_date' => '2026-12-03',
                'reason' => 'Family matter',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.current_approval_step', 1)
            ->assertJsonCount(2, 'data.approval_steps');
        $requestId = $request->json('data.id');

        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [$fixture['third_owner']->id]);
        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.current_approval_step', 2);

        $this->asOwner($fixture['third_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", ['decision' => 'approve'])
            ->assertForbidden()
            ->assertJsonPath('code', 'NOT_CURRENT_APPROVER');

        $this->asOwner($fixture['second_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.current_approval_step', null);

        $storedRequest = LeaveRequest::query()->findOrFail($requestId);
        $this->assertSame(
            (int) $fixture['second_owner']->id,
            (int) $storedRequest->workflow_snapshot['steps'][1]['approver_user_id'],
        );
        $this->assertDatabaseCount('leave_request_events', 3);

        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson("/api/v1/leave/me/requests/{$requestId}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'LEAVE_REQUEST_NOT_PENDING');
    }

    public function test_overlapping_pending_requests_are_rejected_and_pending_request_can_be_cancelled(): void
    {
        $fixture = $this->createFixture();
        $leaveTypeId = $this->createLeaveType($fixture['owner'], $fixture['tenant']);
        $inactiveType = $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson('/api/v1/leave/types', [
                'code' => 'UNPAID',
                'name' => 'Unpaid Leave',
            ])
            ->assertCreated();
        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->patchJson('/api/v1/leave/types/'.$inactiveType->json('data.id'), ['is_active' => false])
            ->assertOk();
        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->getJson('/api/v1/leave/me/types')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $leaveTypeId);
        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [$fixture['owner']->id]);

        $first = $this->submitRequest($fixture, $leaveTypeId, '2026-12-10', '2026-12-12')
            ->assertCreated();
        $firstId = $first->json('data.id');

        $this->submitRequest($fixture, $leaveTypeId, '2026-12-12', '2026-12-14')
            ->assertStatus(409)
            ->assertJsonPath('code', 'LEAVE_REQUEST_OVERLAP');

        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson("/api/v1/leave/me/requests/{$firstId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.current_approval_step', null)
            ->assertJsonPath('data.approval_steps.0.status', 'cancelled');

        $this->submitRequest($fixture, $leaveTypeId, '2026-12-12', '2026-12-14')
            ->assertCreated();
    }

    public function test_leave_api_rejects_identity_spoofing_and_hides_other_tenants(): void
    {
        $fixture = $this->createFixture();
        $foreign = $this->createFixture();
        $leaveTypeId = $this->createLeaveType($fixture['owner'], $fixture['tenant']);
        $foreignLeaveTypeId = $this->createLeaveType($foreign['owner'], $foreign['tenant']);

        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->putJson('/api/v1/leave/approval-workflow', [
                'approver_user_ids' => [$foreign['owner']->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_APPROVER');
        $this->setWorkflow($fixture['owner'], $fixture['tenant'], [$fixture['owner']->id]);

        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson('/api/v1/leave/me/requests', [
                'leave_type_id' => $foreignLeaveTypeId,
                'start_date' => '2026-12-20',
                'end_date' => '2026-12-20',
                'reason' => 'Personal matter',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('leave_type_id');

        $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson('/api/v1/leave/me/requests', [
                'leave_type_id' => $leaveTypeId,
                'start_date' => '2026-12-20',
                'end_date' => '2026-12-20',
                'reason' => 'Personal matter',
                'tenant_id' => $foreign['tenant']->id,
                'employee_id' => $foreign['employee']->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tenant_id', 'employee_id']);

        $request = $this->submitRequest($fixture, $leaveTypeId, '2026-12-20', '2026-12-20')
            ->assertCreated();
        $requestId = $request->json('data.id');

        $this->asOwner($foreign['owner'], $foreign['tenant'])
            ->getJson("/api/v1/leave/requests/{$requestId}")
            ->assertNotFound();

        $this->asEmployee($foreign['employee_user'], $foreign['tenant'])
            ->getJson("/api/v1/leave/me/requests/{$requestId}")
            ->assertNotFound();

        $this->asOwner($fixture['second_owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", [
                'decision' => 'reject',
                'reason' => 'Not authorized for this step.',
            ])
            ->assertForbidden();

        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", ['decision' => 'reject'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->asOwner($fixture['owner'], $fixture['tenant'])
            ->postJson("/api/v1/leave/requests/{$requestId}/decision", [
                'decision' => 'reject',
                'reason' => 'Insufficient staffing coverage.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.approval_steps.0.decision_reason', 'Insufficient staffing coverage.');
    }

    /**
     * @return array{
     *   tenant: Tenant,
     *   owner: User,
     *   second_owner: User,
     *   third_owner: User,
     *   employee_user: User,
     *   employee: Employee
     * }
     */
    private function createFixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = $this->createMember($tenant, 'owner');
        $secondOwner = $this->createMember($tenant, 'owner');
        $thirdOwner = $this->createMember($tenant, 'owner');
        $employeeUser = $this->createMember($tenant, 'employee');
        $employee = Employee::factory()->forTenant($tenant)->create();

        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'user_id' => $employeeUser->getKey(),
            'effective_from' => '2026-01-01',
            'created_by_user_id' => $owner->getKey(),
        ]);

        return [
            'tenant' => $tenant,
            'owner' => $owner,
            'second_owner' => $secondOwner,
            'third_owner' => $thirdOwner,
            'employee_user' => $employeeUser,
            'employee' => $employee,
        ];
    }

    private function createMember(Tenant $tenant, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->tenants()->attach($tenant->getKey(), ['role' => $role]);

        return $user;
    }

    private function createLeaveType(User $owner, Tenant $tenant): string
    {
        $response = $this->asOwner($owner, $tenant)
            ->postJson('/api/v1/leave/types', [
                'code' => 'ANNUAL',
                'name' => 'Annual Leave',
                'description' => 'Tenant-defined paid leave.',
            ])
            ->assertCreated();

        return $response->json('data.id');
    }

    /**
     * @param  list<int>  $approverUserIds
     */
    private function setWorkflow(User $owner, Tenant $tenant, array $approverUserIds): void
    {
        $this->asOwner($owner, $tenant)
            ->putJson('/api/v1/leave/approval-workflow', [
                'approver_user_ids' => $approverUserIds,
            ])
            ->assertOk();
    }

    /**
     * @param  array{tenant: Tenant, employee_user: User}  $fixture
     */
    private function submitRequest(
        array $fixture,
        string $leaveTypeId,
        string $startDate,
        string $endDate,
    ): TestResponse {
        return $this->asEmployee($fixture['employee_user'], $fixture['tenant'])
            ->postJson('/api/v1/leave/me/requests', [
                'leave_type_id' => $leaveTypeId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'reason' => 'Personal matter',
            ]);
    }

    private function asOwner(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->getKey());
    }

    private function asEmployee(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)
            ->withHeader('X-Tenant-ID', $tenant->getKey())
            ->withHeader('Accept', 'application/json');
    }
}
