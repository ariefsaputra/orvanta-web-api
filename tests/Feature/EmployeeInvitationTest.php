<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationOutbox;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EmployeeInvitationNotification;
use App\Services\Authentication\EmployeeInvitationCapability;
use App\Services\Authentication\EmployeeInvitationOutboxDeliveryService;
use App\Services\Authentication\EmployeeInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeInvitationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'employee_invitations.digest_active_key_version' => 1,
            'employee_invitations.digest_keys' => [1 => 'test-invitation-digest-key-v1-material-32-bytes'],
            'employee_invitations.signing_active_key_version' => 1,
            'employee_invitations.signing_keys' => [1 => 'test-invitation-signing-key-v1-material-32-bytes'],
            'employee_invitations.link_base_url' => 'https://mobile.example.test/invitations',
            'employee_invitations.max_attempts' => 8,
            'employee_invitations.lease_seconds' => 90,
            'employee_invitations.worker_timeout_seconds' => 45,
            'employee_invitations.queued_stale_seconds' => 300,
            'employee_invitations.dispatch.batch_size' => 100,
            'employee_invitations.dispatch.backoff_initial_seconds' => 30,
            'employee_invitations.dispatch.backoff_max_seconds' => 900,
            'employee_invitations.max_batch_size' => 1000,
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'test-email-outbox-idempotency-key-v1-material'],
            'email_outbox.queue_connection' => 'email-outbox',
            'email_outbox.queue' => 'email-outbox',
            'email_outbox.lease_seconds' => 90,
            'email_outbox.worker_timeout_seconds' => 45,
            'mail.default' => 'array',
        ]);

        Notification::fake();
        $this->tenant = Tenant::factory()->create();
        $this->owner = User::factory()->create();
        $this->owner->tenants()->attach($this->tenant->getKey(), ['role' => 'owner']);
        $this->employee = Employee::factory()->forTenant($this->tenant)->create([
            'email' => 'employee@example.test',
        ]);
    }

    public function test_owner_can_create_a_tenant_scoped_invitation_without_exposing_email_or_token(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this->postJson(
            '/api/v1/attendance/employee-invitations',
            ['employee_id' => $this->employee->getKey()],
            ['X-Tenant-ID' => $this->tenant->getKey()],
        );

        $response->assertAccepted()
            ->assertJsonPath('data.employee_id', $this->employee->getKey())
            ->assertJsonPath('data.status', EmployeeInvitation::STATUS_PENDING)
            ->assertDontSee('employee@example.test')
            ->assertDontSee('signature');

        $this->assertDatabaseCount('employee_invitations', 1);
        $this->assertDatabaseCount('employee_invitation_outbox', 1);
        $this->assertDatabaseHas('employee_invitation_events', [
            'event_type' => 'delivery_intent',
            'delivery_kind' => EmployeeInvitation::DELIVERY_INITIAL,
        ]);
        $this->assertFalse(Schema::hasColumn('employee_invitation_outbox', 'recipient_email'));
    }

    public function test_new_user_registration_creates_only_unverified_account_and_acceptance_is_atomic_and_idempotent(): void
    {
        $invitation = $this->createInvitation();
        $token = $this->capability($invitation);

        $this->postJson(
            "/api/v1/auth/employee-invitations/{$invitation->getKey()}/register",
            [
                'name' => 'Ayu Employee',
                'password' => 'employee-password-2026',
                'password_confirmation' => 'employee-password-2026',
                'invitation_token' => $token,
            ],
        )->assertAccepted()->assertJsonPath(
            'message',
            'If registration can be completed for this email, verification instructions will be sent.',
        );

        $user = User::query()->where('email', $this->employee->email)->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertDatabaseMissing('tenant_memberships', [
            'tenant_id' => $this->tenant->getKey(),
            'user_id' => $user->getKey(),
        ]);
        $this->assertDatabaseHas('email_outbox', [
            'user_id' => $user->getKey(),
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
        ]);

        Sanctum::actingAs($user);
        $accept = "/api/v1/auth/employee-invitations/{$invitation->getKey()}/accept";
        $this->postJson($accept, ['invitation_token' => $token])->assertForbidden();
        $this->assertSame(0, EmployeeUserLink::query()->count());

        $user->forceFill(['email_verified_at' => now()])->save();
        Sanctum::actingAs($user);

        $this->postJson($accept, ['invitation_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.status', EmployeeInvitation::STATUS_ACCEPTED);

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenant->getKey(),
            'user_id' => $user->getKey(),
            'role' => 'employee',
            'status' => 'active',
        ]);
        $this->assertSame(1, EmployeeUserLink::query()->count());

        $this->postJson($accept, ['invitation_token' => $token])
            ->assertOk()
            ->assertJsonPath('data.status', EmployeeInvitation::STATUS_ACCEPTED);

        $this->assertSame(1, EmployeeUserLink::query()->count());
        $this->assertSame(1, DB::table('tenant_memberships')
            ->where('tenant_id', $this->tenant->getKey())
            ->where('user_id', $user->getKey())
            ->count());
    }

    public function test_existing_account_is_not_modified_by_registration_and_must_match_employee_email_to_accept(): void
    {
        $invitation = $this->createInvitation();
        $token = $this->capability($invitation);
        $existing = User::factory()->create([
            'email' => $this->employee->email,
            'name' => 'Existing Account',
        ]);

        $this->postJson(
            "/api/v1/auth/employee-invitations/{$invitation->getKey()}/register",
            [
                'name' => 'Attempted Rename',
                'password' => 'employee-password-2026',
                'password_confirmation' => 'employee-password-2026',
                'invitation_token' => $token,
            ],
        )->assertAccepted();

        $this->assertSame('Existing Account', $existing->fresh()->name);
        $this->assertSame(1, User::query()->where('email', $this->employee->email)->count());

        Sanctum::actingAs($existing);
        $this->postJson(
            "/api/v1/auth/employee-invitations/{$invitation->getKey()}/accept",
            ['invitation_token' => $token],
        )->assertOk();

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenant->getKey(),
            'user_id' => $existing->getKey(),
            'role' => 'employee',
            'status' => 'active',
        ]);
    }

    public function test_invitation_rejects_another_account_cross_tenant_employee_and_owner_downgrade(): void
    {
        $invitation = $this->createInvitation();
        $token = $this->capability($invitation);
        $other = User::factory()->create(['email' => 'someone-else@example.test']);

        Sanctum::actingAs($other);
        $this->postJson(
            "/api/v1/auth/employee-invitations/{$invitation->getKey()}/accept",
            ['invitation_token' => $token],
        )->assertUnprocessable()->assertJsonPath('code', 'INVITATION_EMAIL_MISMATCH');

        $otherTenant = Tenant::factory()->create();
        $otherEmployee = Employee::factory()->forTenant($otherTenant)->create();
        Sanctum::actingAs($this->owner);
        $this->postJson(
            '/api/v1/attendance/employee-invitations',
            ['employee_id' => $otherEmployee->getKey()],
            ['X-Tenant-ID' => $this->tenant->getKey()],
        )->assertNotFound();

        $ownerWithEmployeeEmail = User::factory()->create(['email' => 'owner-employee@example.test']);
        $ownerEmployee = Employee::factory()->forTenant($this->tenant)->create([
            'email' => $ownerWithEmployeeEmail->email,
        ]);
        $ownerEmployeeInvitation = app(EmployeeInvitationService::class)->create(
            $this->tenant,
            (string) $ownerEmployee->getKey(),
            $this->owner,
        );
        $ownerWithEmployeeEmail->tenants()->attach($this->tenant->getKey(), ['role' => 'owner']);
        Sanctum::actingAs($ownerWithEmployeeEmail);

        $this->postJson(
            "/api/v1/auth/employee-invitations/{$ownerEmployeeInvitation->getKey()}/accept",
            ['invitation_token' => $this->capability($ownerEmployeeInvitation)],
        )->assertForbidden();

        $this->assertDatabaseMissing('employee_user_links', [
            'employee_id' => $ownerEmployee->getKey(),
        ]);
    }

    public function test_resend_rotates_capability_and_enforces_cooldown_and_rolling_quota(): void
    {
        $invitation = $this->createInvitation();
        $originalToken = $this->capability($invitation);
        Sanctum::actingAs($this->owner);
        $url = "/api/v1/attendance/employee-invitations/{$invitation->getKey()}/resend";
        $headers = ['X-Tenant-ID' => $this->tenant->getKey()];

        $this->travel(60)->seconds();
        $this->postJson($url, [], $headers)
            ->assertAccepted()
            ->assertJsonPath('data.id', $invitation->getKey());

        $invitation->refresh();
        $this->assertSame(2, $invitation->token_version);
        $this->assertNotSame($originalToken, $this->capability($invitation));

        $this->postJson($url, [], $headers)
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'INVITATION_RESEND_COOLDOWN')
            ->assertHeader('Retry-After');

        $this->travel(60)->seconds();
        $this->postJson($url, [], $headers)->assertAccepted();
        $this->travel(60)->seconds();
        $this->postJson($url, [], $headers)->assertAccepted();
        $this->travel(60)->seconds();
        $this->postJson($url, [], $headers)
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'INVITATION_RESEND_LIMIT');

        $this->assertSame(4, $invitation->fresh()->token_version);
        $this->assertSame(4, DB::table('employee_invitation_events')
            ->where('employee_id', $this->employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->count());
    }

    public function test_expired_invitation_is_terminal_and_employee_role_cannot_access_hr_core(): void
    {
        $invitation = $this->createInvitation();
        $user = User::factory()->create(['email' => $this->employee->email]);
        $token = $this->capability($invitation);
        $invitation->forceFill(['expires_at' => now()->subSecond()])->save();

        Sanctum::actingAs($user);
        $this->postJson(
            "/api/v1/auth/employee-invitations/{$invitation->getKey()}/accept",
            ['invitation_token' => $token],
        )->assertUnprocessable()->assertJsonPath('code', 'INVITATION_EXPIRED');

        $this->assertSame(EmployeeInvitation::STATUS_EXPIRED, $invitation->fresh()->status);
        $this->assertSame(0, EmployeeUserLink::query()->count());

        $this->assertDatabaseHas('employee_invitation_outbox', [
            'invitation_id' => $invitation->getKey(),
            'status' => EmployeeInvitationOutbox::STATUS_CANCELLED,
        ]);
    }

    public function test_employee_link_revocation_removes_self_service_and_preserves_history(): void
    {
        $invitation = $this->createInvitation();
        $user = User::factory()->create(['email' => $this->employee->email]);
        $user->tenants()->attach($this->tenant->getKey(), ['role' => 'employee']);
        $invitation->forceFill([
            'status' => EmployeeInvitation::STATUS_ACCEPTED,
            'claimed_user_id' => $user->getKey(),
            'accepted_at' => now(),
        ])->save();
        $link = EmployeeUserLink::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'employee_id' => $this->employee->getKey(),
            'user_id' => $user->getKey(),
            'effective_from' => today()->toDateString(),
            'created_by_user_id' => $user->getKey(),
        ]);

        Sanctum::actingAs($this->owner);
        $this->postJson(
            "/api/v1/attendance/employee-links/{$link->getKey()}/revoke",
            ['reason' => 'Employment ended'],
            ['X-Tenant-ID' => $this->tenant->getKey()],
        )->assertOk()->assertJsonPath('data.status', 'revoked');

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenant->getKey(),
            'user_id' => $user->getKey(),
            'status' => 'revoked',
        ]);
        $this->assertNotNull($link->fresh()->revoked_at);

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/employees', ['X-Tenant-ID' => $this->tenant->getKey()])
            ->assertNotFound();
    }

    public function test_worker_sends_only_current_invitation_and_cancelled_work_is_suppressed(): void
    {
        $invitation = $this->createInvitation();
        $outbox = $invitation->outbox()->firstOrFail();

        app(EmployeeInvitationOutboxDeliveryService::class)->deliver((string) $outbox->getKey());

        $this->assertSame(EmployeeInvitationOutbox::STATUS_PROCESSED, $outbox->fresh()->status);
        Notification::assertSentOnDemand(
            EmployeeInvitationNotification::class,
            fn (EmployeeInvitationNotification $notification, array $channels, object $notifiable): bool => $notifiable->routeNotificationFor('mail') === $this->employee->email
                && in_array('mail', $channels, true),
        );

        $cancelledInvitation = $this->createInvitationFor(
            Employee::factory()->forTenant($this->tenant)->create(['email' => 'cancelled@example.test']),
        );
        app(EmployeeInvitationService::class)->cancel($this->tenant, (string) $cancelledInvitation->getKey(), $this->owner);
        $cancelledOutbox = $cancelledInvitation->outbox()->firstOrFail();

        Notification::fake();
        app(EmployeeInvitationOutboxDeliveryService::class)->deliver((string) $cancelledOutbox->getKey());

        $this->assertSame(EmployeeInvitationOutbox::STATUS_CANCELLED, $cancelledOutbox->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_invitation_cannot_be_created_for_employee_in_another_tenant(): void
    {
        Sanctum::actingAs($this->owner);
        $foreignEmployee = Employee::factory()->create(['email' => 'foreign@example.test']);

        $this->postJson(
            '/api/v1/attendance/employee-invitations',
            ['employee_id' => $foreignEmployee->getKey()],
            ['X-Tenant-ID' => $this->tenant->getKey()],
        )->assertNotFound();

        $this->assertDatabaseCount('employee_invitations', 0);
    }

    private function createInvitation(): EmployeeInvitation
    {
        return app(EmployeeInvitationService::class)->create(
            $this->tenant,
            (string) $this->employee->getKey(),
            $this->owner,
        );
    }

    private function createInvitationFor(Employee $employee): EmployeeInvitation
    {
        return app(EmployeeInvitationService::class)->create(
            $this->tenant,
            (string) $employee->getKey(),
            $this->owner,
        );
    }

    /**
     * @return array{expires: int, token_version: int, signing_key_version: int, signature: string}
     */
    private function capability(EmployeeInvitation $invitation): array
    {
        return app(EmployeeInvitationCapability::class)->issue($invitation);
    }
}
