<?php

namespace Tests\Feature;

use App\Jobs\SendOperationalNotificationEmail;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\OperationalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\OperationalNotificationMail;
use App\Services\OperationalNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class OperationalNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_and_read_are_limited_to_recipient_and_current_employee_link(): void
    {
        [$tenant, $owner, $user, $employee] = $this->fixture();
        [$otherTenant, $otherOwner, $otherUser, $otherEmployee] = $this->fixture();
        $event = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        OperationalNotification::factory()->forEmployee($otherEmployee, $otherUser)->create();
        $response = $this->asUser($user, $tenant)->getJson('/api/v1/notifications')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $event->id);
        $this->assertArrayNotHasKey('email_status', $response->json('data.0'));
        $this->assertArrayNotHasKey('employee_id', $response->json('data.0'));
        $this->asUser($otherUser, $otherTenant)->patchJson('/api/v1/notifications/'.$event->id.'/read')->assertNotFound();
        $this->asUser($owner, $tenant)->patchJson('/api/v1/notifications/'.$event->id.'/read')->assertNotFound();
        $this->asUser($user, $tenant)->patchJson('/api/v1/notifications/'.$event->id.'/read')->assertOk()->assertJsonPath('data.id', $event->id);
        $firstRead = $event->refresh()->read_at;
        $this->assertNotNull($firstRead);
        $this->asUser($user, $tenant)->patchJson('/api/v1/notifications/'.$event->id.'/read')->assertOk();
        $this->assertEquals($firstRead, $event->refresh()->read_at);
        EmployeeUserLink::query()->where('employee_id', $employee->id)->update(['revoked_at' => now(), 'effective_to' => now()->toDateString()]);
        $this->asUser($user, $tenant)->getJson('/api/v1/notifications')->assertForbidden();
        $this->asUser($user, $tenant)->patchJson('/api/v1/notifications/'.$event->id.'/read')->assertForbidden();
    }

    public function test_email_is_generic_rechecked_and_failure_is_visible_to_owner(): void
    {
        [$tenant, $owner, $user, $employee] = $this->fixture();
        $event = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        Notification::fake();
        app(OperationalNotificationService::class)->deliverEmail($event->id);
        Notification::assertSentTo($user, OperationalNotificationMail::class);
        $this->assertDatabaseHas('operational_notifications', ['id' => $event->id, 'email_status' => 'sent']);
        app(OperationalNotificationService::class)->deliverEmail($event->id);
        Notification::assertSentToTimes($user, OperationalNotificationMail::class, 1);
        $mail = (new OperationalNotificationMail)->toMail($user);
        $this->assertStringNotContainsString($event->subject_id, json_encode($mail->toArray(), JSON_THROW_ON_ERROR));

        $revoked = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->update(['status' => 'revoked']);
        app(OperationalNotificationService::class)->deliverEmail($revoked->id);
        $this->assertDatabaseHas('operational_notifications', ['id' => $revoked->id, 'email_status' => 'skipped', 'email_error_code' => 'membership_unavailable']);
        $failed = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        (new SendOperationalNotificationEmail($failed->id))->failed(new RuntimeException('provider detail'));
        $this->asUser($owner, $tenant)->getJson('/api/v1/notifications/delivery-issues')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonFragment(['error_code' => 'email_delivery_failed']);
        $this->assertSame('email_delivery_failed', $failed->refresh()->email_error_code);
    }

    public function test_database_queue_worker_delivers_a_transactional_notification(): void
    {
        [$tenant, $owner, $user, $employee] = $this->fixture();
        Notification::fake();
        DB::transaction(function () use ($tenant, $employee): void {
            app(OperationalNotificationService::class)->forEmployee(
                $tenant, $employee->id, 'payslip_published', (string) Str::uuid(), ['period' => '2025-01'],
            );
        });
        $event = OperationalNotification::query()->sole();
        $this->assertSame(1, DB::table('jobs')->where('queue', 'email-outbox')->count());
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'email-outbox', '--once' => true, '--timeout' => 45]));
        Notification::assertSentTo($user, OperationalNotificationMail::class);
        $this->assertSame('sent', $event->refresh()->email_status);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'email-outbox')->count());
    }

    public function test_delivery_failure_is_sanitized_and_remains_retryable(): void
    {
        [$tenant, $owner, $user, $employee] = $this->fixture();
        $event = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('provider secret'));
        try {
            app(OperationalNotificationService::class)->deliverEmail($event->id);
            $this->fail('Delivery must fail when the provider fails.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operational notification email delivery failed.', $exception->getMessage());
        }
        $this->assertSame('queued', $event->refresh()->email_status);
    }

    public function test_notification_foreign_keys_and_guarded_migration(): void
    {
        [$tenant, $owner, $user, $employee] = $this->fixture();
        [, , $otherUser, $otherEmployee] = $this->fixture();
        foreach ([
            ['tenant_id' => $tenant->id, 'employee_id' => $otherEmployee->id, 'recipient_user_id' => $user->id],
            ['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'recipient_user_id' => $otherUser->id],
        ] as $attributes) {
            try {
                OperationalNotification::factory()->create($attributes);
                $this->fail('Cross-tenant reference must be rejected.');
            } catch (QueryException $exception) {
                $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
            }
        }
        $notification = OperationalNotification::factory()->forEmployee($employee, $user)->create();
        $migration = require database_path('migrations/2026_11_15_070714_create_operational_notifications_table.php');
        try {
            $migration->down();
            $this->fail('A nonempty notification table must not be dropped.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot roll back operational notifications', $exception->getMessage());
        }
        $notification->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('operational_notifications'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('operational_notifications'));
    }

    /** @return array{Tenant, User, User, Employee} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        CompanyProfile::factory()->forTenant($tenant)->create();
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $employee = Employee::factory()->forTenant($tenant)->create();
        EmployeeUserLink::factory()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $user->id,
            'effective_from' => '2025-01-01', 'created_by_user_id' => $owner->id,
        ]);

        return [$tenant, $owner, $user, $employee];
    }

    private function asUser(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)->withHeader('X-Tenant-ID', $tenant->id)->withHeader('Accept', 'application/json');
    }
}
