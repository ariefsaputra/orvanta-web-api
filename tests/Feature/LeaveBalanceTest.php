<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LeaveBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_and_final_approval_use_calendar_days(): void
    {
        $f = $this->fixture();
        $this->allocate($f, 5)->assertOk()->assertJsonPath('data.available_days', 5);
        $request = $this->submit($f, '2026-12-05', '2026-12-07')->assertCreated()->json('data.id');
        $this->mine($f)->assertJsonPath('data.0.reserved_days', 3)->assertJsonPath('data.0.available_days', 2);
        $this->as($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$request}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->mine($f)->assertJsonPath('data.0.reserved_days', 0)->assertJsonPath('data.0.used_days', 3);
        $this->assertDatabaseHas('leave_balance_reservations', ['leave_request_id' => $request, 'days' => 3, 'status' => 'used']);
        $this->assertDatabaseCount('leave_balance_events', 1);
        $this->as($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$request}/decision", ['decision' => 'approve'])
            ->assertConflict();
        $this->mine($f)->assertJsonPath('data.0.used_days', 3);
    }

    public function test_balance_factory_keeps_related_records_in_the_same_tenant(): void
    {
        $balance = LeaveBalance::factory()->create();
        $this->assertDatabaseHas('employees', ['id' => $balance->employee_id, 'tenant_id' => $balance->tenant_id]);
        $this->assertDatabaseHas('leave_types', ['id' => $balance->leave_type_id, 'tenant_id' => $balance->tenant_id]);
    }

    public function test_rejection_and_cancellation_release_reservations(): void
    {
        $f = $this->fixture();
        $this->allocate($f, 2)->assertOk();
        $first = $this->submit($f, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $this->as($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$first}/decision", [
            'decision' => 'reject', 'reason' => 'Not approved',
        ])->assertOk();
        $this->mine($f)->assertJsonPath('data.0.available_days', 2);
        $second = $this->submit($f, '2026-12-03', '2026-12-04')->assertCreated()->json('data.id');
        $this->as($f['employeeUser'], $f['tenant'])->postJson("/api/v1/leave/me/requests/{$second}/cancel")->assertOk();
        $this->mine($f)->assertJsonPath('data.0.available_days', 2)->assertJsonPath('data.0.used_days', 0);
        $this->assertDatabaseHas('leave_balance_reservations', ['leave_request_id' => $first, 'status' => 'released']);
        $this->assertDatabaseHas('leave_balance_reservations', ['leave_request_id' => $second, 'status' => 'released']);
    }

    public function test_balance_stays_reserved_until_final_approval_even_if_tracking_is_disabled(): void
    {
        $f = $this->fixture();
        $secondOwner = User::factory()->create(['email_verified_at' => now()]);
        $secondOwner->tenants()->attach($f['tenant']->id, ['role' => 'owner']);
        $this->as($f['owner'], $f['tenant'])->putJson('/api/v1/leave/approval-workflow', [
            'approver_user_ids' => [$f['owner']->id, $secondOwner->id],
        ])->assertOk();
        $this->allocate($f, 4)->assertOk();
        $request = $this->submit($f, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $this->as($f['owner'], $f['tenant'])->patchJson("/api/v1/leave/types/{$f['type']->id}", ['tracks_balance' => false])->assertOk();
        $this->as($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$request}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->mine($f)->assertJsonPath('data.0.reserved_days', 2)->assertJsonPath('data.0.used_days', 0);
        $this->as($secondOwner, $f['tenant'])->postJson("/api/v1/leave/requests/{$request}/decision", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->mine($f)->assertJsonPath('data.0.reserved_days', 0)->assertJsonPath('data.0.used_days', 2);
    }

    public function test_insufficient_balance_cross_year_and_reductions_are_rejected(): void
    {
        $f = $this->fixture();
        $this->submit($f, '2026-12-01', '2026-12-01')->assertConflict()->assertJsonPath('code', 'INSUFFICIENT_LEAVE_BALANCE');
        $this->allocate($f, 2)->assertOk();
        $this->submit($f, '2026-12-31', '2027-01-01')->assertUnprocessable()->assertJsonPath('code', 'LEAVE_BALANCE_CROSS_YEAR');
        $this->submit($f, '2026-12-01', '2026-12-02')->assertCreated();
        $this->submit($f, '2026-12-04', '2026-12-04')->assertConflict()->assertJsonPath('code', 'INSUFFICIENT_LEAVE_BALANCE');
        $this->allocate($f, 1)->assertConflict()->assertJsonPath('code', 'LEAVE_BALANCE_BELOW_COMMITTED');
        $this->allocate($f, 2)->assertOk();
        $this->assertDatabaseCount('leave_balance_events', 1);
        $this->assertDatabaseCount('leave_requests', 1);
    }

    public function test_existing_requests_remain_untracked_after_type_is_enabled(): void
    {
        $f = $this->fixture(false);
        $request = $this->submit($f, '2026-12-01', '2026-12-02')->assertCreated()->json('data.id');
        $this->as($f['owner'], $f['tenant'])->patchJson("/api/v1/leave/types/{$f['type']->id}", ['tracks_balance' => true])->assertOk();
        $this->allocate($f, 5)->assertOk();
        $this->as($f['owner'], $f['tenant'])->postJson("/api/v1/leave/requests/{$request}/decision", ['decision' => 'approve'])->assertOk();
        $this->mine($f)->assertJsonPath('data.0.available_days', 5)->assertJsonPath('data.0.used_days', 0);
        $this->assertDatabaseMissing('leave_balance_reservations', ['leave_request_id' => $request]);
    }

    public function test_owner_and_tenant_boundaries_apply_to_balances(): void
    {
        $f = $this->fixture();
        $foreign = $this->fixture();
        $url = "/api/v1/leave/employees/{$f['employee']->id}/balances/{$f['type']->id}/2026";
        $this->as($f['employeeUser'], $f['tenant'])->putJson($url, ['allocated_days' => 10])->assertForbidden();
        $this->as($foreign['owner'], $foreign['tenant'])->putJson($url, ['allocated_days' => 10])->assertNotFound();
        $this->as($f['owner'], $f['tenant'])->putJson($url, ['allocated_days' => 10, 'tenant_id' => $foreign['tenant']->id])->assertUnprocessable();
        $this->as($f['owner'], $f['tenant'])
            ->putJson("/api/v1/leave/employees/{$f['employee']->id}/balances/{$foreign['type']->id}/2026", ['allocated_days' => 10])
            ->assertNotFound();
        $this->allocate($f, 10)->assertOk();
        $this->as($foreign['owner'], $foreign['tenant'])->getJson("/api/v1/leave/employees/{$f['employee']->id}/balances")->assertNotFound();
        $this->as($foreign['employeeUser'], $foreign['tenant'])->getJson('/api/v1/leave/me/balances')->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return array<string, mixed> */
    private function fixture(bool $tracked = true): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $employeeUser = User::factory()->create(['email_verified_at' => now()]);
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);
        $employee = Employee::factory()->forTenant($tenant)->create();
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $employeeUser->id,
            'effective_from' => '2026-01-01', 'created_by_user_id' => $owner->id,
        ]);
        $type = LeaveType::factory()->forTenant($tenant)->create(['tracks_balance' => $tracked]);
        $this->as($owner, $tenant)->putJson('/api/v1/leave/approval-workflow', ['approver_user_ids' => [$owner->id]])->assertOk();

        return compact('tenant', 'owner', 'employeeUser', 'employee', 'type');
    }

    /** @param array<string, mixed> $f */
    private function allocate(array $f, int $days): TestResponse
    {
        return $this->as($f['owner'], $f['tenant'])->putJson(
            "/api/v1/leave/employees/{$f['employee']->id}/balances/{$f['type']->id}/2026",
            ['allocated_days' => $days],
        );
    }

    /** @param array<string, mixed> $f */
    private function submit(array $f, string $start, string $end): TestResponse
    {
        return $this->as($f['employeeUser'], $f['tenant'])->postJson('/api/v1/leave/me/requests', [
            'leave_type_id' => $f['type']->id, 'start_date' => $start, 'end_date' => $end, 'reason' => 'Leave',
        ]);
    }

    /** @param array<string, mixed> $f */
    private function mine(array $f): TestResponse
    {
        return $this->as($f['employeeUser'], $f['tenant'])->getJson('/api/v1/leave/me/balances');
    }

    private function as(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }
}
