<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\OvertimeRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class OvertimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_hr_can_read_overtime_identity_but_hr_cannot_decide(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $hr = $this->member($f['tenant'], 'hr');
        $this->workflow($f, [$f['owner']->id]);
        $id = $this->asUser($f['employee_user'], $f['tenant'])
            ->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated()->json('data.id');
        $employee = $f['employee'];
        $employee->delete();
        foreach ([$f['owner'], $hr] as $user) {
            $this->asUser($user, $f['tenant'])->getJson('/api/v1/overtime/requests')
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $employee->id)
                ->assertJsonPath('data.0.employee.employee_number', $employee->employee_number);
            $this->asUser($user, $f['tenant'])->getJson("/api/v1/overtime/requests/{$id}")
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.employee.id', $employee->id);
        }
        $this->asUser($f['employee_user'], $f['tenant'])->getJson('/api/v1/overtime/requests')->assertForbidden();
        $this->asUser($foreign['owner'], $foreign['tenant'])->getJson("/api/v1/overtime/requests/{$id}")->assertNotFound();
        $this->asUser($hr, $foreign['tenant'])->getJson('/api/v1/overtime/requests')->assertNotFound();
        $this->asUser($hr, $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertForbidden();
        $hr->tenants()->updateExistingPivot($f['tenant']->id, ['status' => 'revoked']);
        $this->asUser($hr, $f['tenant'])->getJson('/api/v1/overtime/requests')->assertNotFound();
    }

    public function test_employee_submission_uses_snapshot_and_sequential_approval(): void
    {
        $f = $this->fixture();
        $this->workflow($f, [$f['owner']->id, $f['second']->id]);
        $response = $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())
            ->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.planned_start_at', '2026-12-01T16:00:00.000000Z')
            ->assertJsonMissingPath('data.approval_steps.0.approver_user_id');
        $id = $response->json('data.id');
        $snapshot = OvertimeRequest::query()->findOrFail($id)->workflow_snapshot;
        $this->workflow($f, [$f['second']->id]);
        $this->asUser($f['second'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertForbidden()->assertJsonPath('code', 'NOT_CURRENT_APPROVER');
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.current_approval_step', 2);
        $this->asUser($f['second'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($snapshot, OvertimeRequest::query()->findOrFail($id)->workflow_snapshot);
        $this->assertSame(3, DB::table('overtime_events')->where('overtime_request_id', $id)->count());
        $event = DB::table('overtime_events')->where('overtime_request_id', $id)->where('event_type', 'approved_step')
            ->where('actor_user_id', $f['owner']->id)->sole();
        $this->assertSame($f['owner']->id, $event->actor_user_id);
        $this->assertSame(1, json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR)['step_order']);
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->asUser($f['employee_user'], $f['tenant'])->postJson("/api/v1/overtime/me/requests/{$id}/cancel")->assertConflict();
    }

    public function test_owner_assignment_stays_pending_and_creator_can_approve_or_cancel(): void
    {
        $f = $this->fixture();
        $this->workflow($f, [$f['owner']->id]);
        $payload = $this->input() + ['employee_id' => $f['employee']->id];
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/overtime/requests', $payload)
            ->assertCreated()->assertJsonPath('data.source', 'owner')->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->asUser($f['employee_user'], $f['tenant'])->postJson("/api/v1/overtime/me/requests/{$id}/cancel")->assertNotFound();
        $this->asUser($f['second'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/cancel")->assertNotFound();
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $payload['planned_start_at'] = '2020-01-01T10:00:00+00:00';
        $payload['planned_end_at'] = '2020-01-01T11:00:00+00:00';
        $id = $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/overtime/requests', $payload)->assertCreated()->json('data.id');
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_overlap_boundaries_rejection_and_cancellation(): void
    {
        $f = $this->fixture();
        $this->workflow($f, [$f['owner']->id]);
        $id = $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated()->json('data.id');
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())
            ->assertConflict()->assertJsonPath('code', 'OVERTIME_OVERLAP');
        $adjacent = $this->input();
        $adjacent['planned_start_at'] = '2026-12-02T01:00:00+07:00';
        $adjacent['planned_end_at'] = '2026-12-02T02:00:00+07:00';
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $adjacent)->assertCreated();
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'reject'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'reject', 'reason' => 'No coverage'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated();
    }

    public function test_validation_tenant_isolation_and_inactive_approver(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $this->asUser($f['owner'], $f['tenant'])->putJson('/api/v1/overtime/approval-workflow', ['approver_user_ids' => [$foreign['owner']->id]])
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_APPROVER');
        $this->workflow($f, [$f['owner']->id]);
        $input = $this->input() + ['tenant_id' => $foreign['tenant']->id, 'employee_id' => $foreign['employee']->id];
        $input['planned_start_at'] = '2026-12-01 10:00:00';
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $input)
            ->assertUnprocessable()->assertJsonValidationErrors(['tenant_id', 'employee_id', 'planned_start_at']);
        $id = $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated()->json('data.id');
        $this->asUser($foreign['owner'], $foreign['tenant'])->getJson("/api/v1/overtime/requests/{$id}")->assertNotFound();
        $this->asUser($foreign['owner'], $foreign['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])->assertNotFound();
        $this->asUser($foreign['employee_user'], $foreign['tenant'])->getJson("/api/v1/overtime/me/requests/{$id}")->assertNotFound();
        $f['owner']->forceFill(['account_status' => 'disabled'])->save();
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])->assertUnauthorized();
        $f['owner']->forceFill(['account_status' => 'active'])->save();
        DB::table('tenant_memberships')->where('tenant_id', $f['tenant']->id)->where('user_id', $f['owner']->id)->update(['status' => 'revoked']);
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve'])->assertNotFound();
        $this->assertSame('pending', OvertimeRequest::query()->findOrFail($id)->status);
    }

    public function test_workflow_and_identity_validation_and_employee_cancellation(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())
            ->assertConflict()->assertJsonPath('code', 'OVERTIME_WORKFLOW_NOT_CONFIGURED');
        $this->asUser($f['employee_user'], $f['tenant'])->putJson('/api/v1/overtime/approval-workflow', ['approver_user_ids' => [$f['owner']->id]])->assertForbidden();
        $this->workflow($f, [$f['owner']->id]);
        $this->asUser($f['owner'], $f['tenant'])->postJson('/api/v1/overtime/requests', $this->input() + ['employee_id' => $foreign['employee']->id])->assertNotFound();
        $invalid = $this->input();
        $invalid['planned_end_at'] = $invalid['planned_start_at'];
        $invalid['reason'] = '   ';
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors(['planned_end_at', 'reason']);
        $invalid = $this->input();
        $invalid['planned_start_at'] = '2026-12-01T10:00:00+00:00';
        $invalid['planned_end_at'] = '2026-12-01T11:00:00+02:00';
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors('planned_end_at');
        $id = $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated()->json('data.id');
        $this->asUser($f['owner'], $f['tenant'])->postJson("/api/v1/overtime/requests/{$id}/decision", ['decision' => 'approve', 'reason' => 'Not allowed'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asUser($f['employee_user'], $f['tenant'])->postJson("/api/v1/overtime/me/requests/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.approval_steps.0.status', 'cancelled');
        $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertCreated();
    }

    public function test_failed_audit_insert_rolls_back_submission(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This failure injection uses a SQLite trigger.');
        }

        $f = $this->fixture();
        $this->workflow($f, [$f['owner']->id]);
        DB::unprepared("CREATE TRIGGER reject_overtime_event BEFORE INSERT ON overtime_events WHEN NEW.event_type = 'submitted' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $this->asUser($f['employee_user'], $f['tenant'])->postJson('/api/v1/overtime/me/requests', $this->input())->assertStatus(500);
            $this->assertDatabaseCount('overtime_requests', 0);
            $this->assertDatabaseCount('overtime_approval_steps', 0);
            $this->assertSame(0, DB::table('overtime_events')->where('event_type', 'submitted')->count());
        } finally {
            DB::unprepared('DROP TRIGGER reject_overtime_event');
        }
    }

    public function test_migration_rollback_is_guarded_and_reversible_when_empty(): void
    {
        $f = $this->fixture();
        $this->workflow($f, [$f['owner']->id]);
        $migration = require database_path('migrations/2026_11_14_132621_create_overtime_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must refuse to discard overtime data.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot roll back overtime', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('overtime_requests'));
        $this->assertDatabaseCount('overtime_workflow_steps', 1);
        DB::table('overtime_events')->delete();
        DB::table('overtime_workflow_steps')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('overtime_requests'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('overtime_requests'));
    }

    /** @return array{tenant: Tenant, owner: User, second: User, employee_user: User, employee: Employee} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = $this->member($tenant, 'owner');
        $second = $this->member($tenant, 'owner');
        $employeeUser = $this->member($tenant, 'employee');
        $employee = Employee::factory()->forTenant($tenant)->create();
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $employeeUser->id,
            'effective_from' => '2026-01-01', 'created_by_user_id' => $owner->id,
        ]);

        return ['tenant' => $tenant, 'owner' => $owner, 'second' => $second, 'employee_user' => $employeeUser, 'employee' => $employee];
    }

    private function member(Tenant $tenant, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id, ['role' => $role]);

        return $user;
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }

    private function workflow(array $fixture, array $approvers): void
    {
        $this->asUser($fixture['owner'], $fixture['tenant'])->putJson('/api/v1/overtime/approval-workflow', ['approver_user_ids' => $approvers])->assertOk();
    }

    private function input(): array
    {
        return ['planned_start_at' => '2026-12-01T23:00:00+07:00', 'planned_end_at' => '2026-12-02T01:00:00+07:00', 'reason' => 'Project work'];
    }
}
