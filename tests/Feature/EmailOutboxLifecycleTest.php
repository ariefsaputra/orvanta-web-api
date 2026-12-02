<?php

namespace Tests\Feature;

use App\Jobs\ProcessEmailOutbox;
use App\Models\EmailOutbox;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\Authentication\EmailDeliveryFailureClassifier;
use App\Services\Authentication\EmailOutboxDeliveryService;
use App\Services\Authentication\EmailOutboxDispatcher;
use App\Services\Authentication\EmailOutboxRecoveryService;
use App\Services\Authentication\EmailOutboxRetentionService;
use App\Services\Authentication\EmailVerificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\TestCase;

class EmailOutboxLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'test-email-outbox-key-v1-0123456789'],
            'email_outbox.queue_connection' => 'email-outbox',
            'email_outbox.max_attempts' => 8,
            'email_outbox.lease_seconds' => 90,
            'email_outbox.queued_stale_seconds' => 300,
            'email_outbox.dispatch.batch_size' => 100,
            'email_outbox.dispatch.backoff_initial_seconds' => 30,
            'email_outbox.dispatch.backoff_max_seconds' => 900,
            'email_outbox.dispatch.alert_after' => 5,
            'email_outbox.retention.terminal_days' => 90,
            'email_outbox.retention.cleanup_enabled' => false,
            'email_outbox.retention.batch_size' => 500,
            'mail.default' => 'array',
        ]);
    }

    public function test_dispatcher_queues_a_bounded_batch_with_only_the_outbox_uuid(): void
    {
        $events = collect(range(1, 3))->map(
            fn (int $number): EmailOutbox => $this->createEvent(
                User::factory()->unverified()->create(['email' => "dispatch{$number}@example.test"]),
            ),
        );

        $result = app(EmailOutboxDispatcher::class)->dispatch(2);

        $this->assertSame(['dispatched' => 2, 'failed' => 0], $result);
        $this->assertSame(2, EmailOutbox::query()->where('status', EmailOutbox::STATUS_QUEUED)->count());
        $this->assertSame(1, EmailOutbox::query()->where('status', EmailOutbox::STATUS_PENDING)->count());
        $this->assertSame(2, DB::table('jobs')->where('queue', 'email-outbox')->count());

        $payload = json_decode(
            (string) DB::table('jobs')->where('queue', 'email-outbox')->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $job = unserialize($payload['data']['command']);

        $this->assertInstanceOf(ProcessEmailOutbox::class, $job);
        $this->assertSame(['outboxId'], array_keys(get_object_vars($job)));
        $this->assertContains($job->outboxId, $events->pluck('id'));
        $this->assertStringNotContainsString('dispatch1@example.test', $payload['data']['command']);
        $this->assertStringNotContainsString('password', strtolower($payload['data']['command']));
        $this->assertStringNotContainsString('verification', strtolower($payload['data']['command']));
    }

    public function test_dispatcher_rolls_back_queue_insert_and_records_a_sanitized_retry(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'dispatch-failure@example.test']),
        );
        config(['queue.connections.email-outbox.table' => 'missing_jobs_table']);

        $result = app(EmailOutboxDispatcher::class)->dispatch(1);

        $event->refresh();
        $this->assertSame(['dispatched' => 0, 'failed' => 1], $result);
        $this->assertSame(EmailOutbox::STATUS_PENDING, $event->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, $event->dispatch_attempts);
        $this->assertSame('dispatch', $event->last_error_stage);
        $this->assertSame('queue_dispatch_failed', $event->last_error_code);
        $this->assertSame(
            'Database queue insertion failed; retry scheduled.',
            $event->error_summary,
        );
    }

    public function test_dispatcher_is_idempotent_for_already_queued_events(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'duplicate-dispatch@example.test']),
        );
        $dispatcher = app(EmailOutboxDispatcher::class);

        $this->assertSame(['dispatched' => 1, 'failed' => 0], $dispatcher->dispatch(1));
        $this->assertSame(['dispatched' => 0, 'failed' => 0], $dispatcher->dispatch(1));
        $this->assertSame(1, DB::table('jobs')->where('queue', 'email-outbox')->count());
        $this->assertSame(EmailOutbox::STATUS_QUEUED, $event->fresh()->status);
    }

    public function test_dispatcher_fails_closed_when_after_commit_is_enabled(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'after-commit@example.test']),
        );
        config(['queue.connections.email-outbox.after_commit' => true]);

        try {
            app(EmailOutboxDispatcher::class)->dispatch(1);
            $this->fail('The dispatcher must reject after-commit queue configuration.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Email outbox requires a database queue with after_commit=false.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(EmailOutbox::STATUS_PENDING, $event->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_queue_insert_rolls_back_when_outbox_transition_fails(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'state-update-failure@example.test']),
        );
        EmailOutbox::saving(function (EmailOutbox $saving): void {
            if ($saving->status === EmailOutbox::STATUS_QUEUED) {
                throw new RuntimeException('Simulated state transition failure.');
            }
        });

        try {
            $result = app(EmailOutboxDispatcher::class)->dispatch(1);
        } finally {
            EmailOutbox::flushEventListeners();
        }

        $event->refresh();
        $this->assertSame(['dispatched' => 0, 'failed' => 1], $result);
        $this->assertSame(EmailOutbox::STATUS_PENDING, $event->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, $event->dispatch_attempts);
    }

    public function test_worker_sends_existing_notification_synchronously_and_marks_processed(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'delivery@example.test']);
        $event = $this->createEvent($user);

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_PROCESSED, $event->status);
        $this->assertNotNull($event->processed_at);
        $this->assertNull($event->lease_token);
        $this->assertSame(1, $event->attempts);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'email-outbox')->count());
    }

    public function test_worker_cancels_delivery_for_verified_users(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'already-verified@example.test']);
        $event = $this->createEvent($user);

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_CANCELLED, $event->status);
        $this->assertSame('user_verified', $event->cancellation_reason);
        $this->assertNotNull($event->cancelled_at);
        $this->assertNull($event->processed_at);
        $this->assertSame(0, $event->attempts);
        Notification::assertNothingSent();
    }

    public function test_transient_provider_failures_are_retried_with_sanitized_diagnostics(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'transient@example.test']);
        $event = $this->createEvent($user);
        $sender = \Mockery::mock(EmailVerificationDelivery::class);
        $sender->shouldReceive('send')->once()->andThrow(
            new TransportException('secret-address@example.test provider response contains private data'),
        );
        $this->app->instance(EmailVerificationDelivery::class, $sender);
        $startedAt = now();

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_PENDING, $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame('transport_failure', $event->last_error_code);
        $this->assertGreaterThanOrEqual($startedAt->timestamp, $event->available_at->timestamp);
        $this->assertLessThanOrEqual(
            $startedAt->copy()->addSeconds(31)->timestamp,
            $event->available_at->timestamp,
        );
        $this->assertStringNotContainsString('secret-address', $event->error_summary);
        $this->assertStringNotContainsString('private data', $event->error_summary);
        $this->assertNull($event->lease_token);
    }

    public function test_permanent_recipient_errors_fail_without_retrying(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'invalid-address@example.test']);
        $event = $this->createEvent($user);
        $sender = \Mockery::mock(EmailVerificationDelivery::class);
        $sender->shouldReceive('send')->once()->andThrow(new RfcComplianceException('private address detail'));
        $this->app->instance(EmailVerificationDelivery::class, $sender);

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame('invalid_recipient_address', $event->last_error_code);
        $this->assertSame(1, $event->attempts);
        $this->assertSame('Recipient address was rejected; delivery stopped.', $event->error_summary);
        $this->assertNotNull($event->failed_at);
    }

    public function test_worker_enforces_the_attempt_limit_and_fences_stale_completion(): void
    {
        config(['email_outbox.max_attempts' => 1]);
        $user = User::factory()->unverified()->create(['email' => 'exhausted@example.test']);
        $event = $this->createEvent($user);
        $sender = \Mockery::mock(EmailVerificationDelivery::class);
        $sender->shouldReceive('send')->once()->andThrow(new TransportException('temporary'));
        $this->app->instance(EmailVerificationDelivery::class, $sender);

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame(1, $event->attempts);

        config(['email_outbox.max_attempts' => 8]);
        $staleEvent = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'stale-worker@example.test']),
        );
        $newLeaseToken = '7ce8a5da-8d85-4be0-ae31-5804051a1b80';
        $sender = \Mockery::mock(EmailVerificationDelivery::class);
        $sender->shouldReceive('send')->once()->andReturnUsing(
            fn () => EmailOutbox::query()->whereKey($staleEvent->id)->update([
                'lease_token' => $newLeaseToken,
            ]),
        );
        $this->app->instance(EmailVerificationDelivery::class, $sender);

        app(EmailOutboxDeliveryService::class)->deliver($staleEvent->id);

        $staleEvent->refresh();
        $this->assertSame(EmailOutbox::STATUS_PROCESSING, $staleEvent->status);
        $this->assertSame($newLeaseToken, $staleEvent->lease_token);
    }

    public function test_recovery_requeues_expired_work_and_fails_exhausted_leases(): void
    {
        $expiredLease = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'expired-lease@example.test']),
            [
                'status' => EmailOutbox::STATUS_PROCESSING,
                'attempts' => 1,
                'processing_started_at' => now()->subMinutes(2),
                'lease_expires_at' => now()->subMinute(),
                'lease_token' => 'b47bf1c4-ef6a-4a46-807b-36dc3bb60d57',
            ],
        );
        $staleQueued = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'stale-queue@example.test']),
            [
                'status' => EmailOutbox::STATUS_QUEUED,
                'queued_at' => now()->subMinutes(10),
            ],
        );
        $exhaustedLease = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'exhausted-lease@example.test']),
            [
                'status' => EmailOutbox::STATUS_PROCESSING,
                'attempts' => 8,
                'processing_started_at' => now()->subMinutes(2),
                'lease_expires_at' => now()->subMinute(),
                'lease_token' => '13dd0e34-6eaa-4ca7-b138-1372ef79b14b',
            ],
        );

        $result = app(EmailOutboxRecoveryService::class)->recover(10);

        $this->assertSame(['requeued' => 2, 'failed' => 1], $result);
        $this->assertSame(EmailOutbox::STATUS_PENDING, $expiredLease->fresh()->status);
        $this->assertNull($expiredLease->fresh()->lease_token);
        $this->assertSame(EmailOutbox::STATUS_PENDING, $staleQueued->fresh()->status);
        $this->assertSame('queue_job_stale', $staleQueued->fresh()->last_error_code);
        $this->assertSame(EmailOutbox::STATUS_FAILED, $exhaustedLease->fresh()->status);
        $this->assertSame('delivery_attempts_exhausted', $exhaustedLease->fresh()->last_error_code);
    }

    public function test_duplicate_jobs_do_not_take_over_an_active_lease_or_send_twice(): void
    {
        Notification::fake();
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'active-lease@example.test']),
            [
                'status' => EmailOutbox::STATUS_PROCESSING,
                'attempts' => 1,
                'processing_started_at' => now(),
                'lease_expires_at' => now()->addMinute(),
                'lease_token' => 'e1c8b220-6ab7-422d-ac3d-2655a1d0ca9d',
            ],
        );

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $this->assertSame(EmailOutbox::STATUS_PROCESSING, $event->fresh()->status);
        Notification::assertNothingSent();
        app(EmailOutboxDeliveryService::class)->deliver('00000000-0000-4000-8000-000000000000');
        Notification::assertNothingSent();
    }

    public function test_recovery_does_not_duplicate_a_stale_queued_event_with_a_live_queue_job(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'queued-still-live@example.test']),
        );
        app(EmailOutboxDispatcher::class)->dispatch(1);
        $event->forceFill(['queued_at' => now()->subMinutes(10)])->save();

        $result = app(EmailOutboxRecoveryService::class)->recover(10);

        $this->assertSame(['requeued' => 0, 'failed' => 0], $result);
        $this->assertSame(EmailOutbox::STATUS_QUEUED, $event->fresh()->status);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'email-outbox')->count());
    }

    public function test_deleted_user_cascade_leaves_an_orphan_job_that_is_a_safe_no_op(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'deleted-before-send@example.test']);
        $event = $this->createEvent($user);
        $outboxId = $event->id;
        $user->delete();

        $this->assertDatabaseMissing('email_outbox', ['id' => $outboxId]);
        app(EmailOutboxDeliveryService::class)->deliver($outboxId);
        Notification::assertNothingSent();
    }

    public function test_dispatch_to_worker_preserves_fresh_signed_url_and_does_not_verify_account(): void
    {
        Notification::fake();
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Outbox User',
            'email' => 'outbox-integration@example.test',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Outbox Company',
            'device_name' => 'Flutter Android',
        ])->assertAccepted();

        $this->assertStringNotContainsString('token', strtolower($response->getContent()));
        $event = EmailOutbox::query()->firstOrFail();
        app(EmailOutboxDispatcher::class)->dispatch(1);

        $jobPayload = json_decode(
            (string) DB::table('jobs')->where('queue', 'email-outbox')->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $job = unserialize($jobPayload['data']['command']);
        $job->handle(app(EmailOutboxDeliveryService::class));

        $event->refresh();
        $user = User::query()->where('email', 'outbox-integration@example.test')->firstOrFail();
        $this->assertSame(EmailOutbox::STATUS_PROCESSED, $event->status);
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmailNotification::class);

        $notification = Notification::sent($user, VerifyEmailNotification::class)->first();
        $mail = $notification->toMail($user);
        $verificationUrl = $mail->actionUrl;
        $query = [];
        parse_str((string) parse_url($verificationUrl, PHP_URL_QUERY), $query);

        $this->assertTrue(URL::hasValidSignature(Request::create($verificationUrl)));
        $this->assertGreaterThan(now()->addMinutes(59)->timestamp, (int) $query['expires']);
        $this->assertLessThanOrEqual(now()->addMinutes(61)->timestamp, (int) $query['expires']);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame(['schema_version' => 1], $event->payload);
    }

    public function test_cleanup_deletes_only_bounded_terminal_records_older_than_retention(): void
    {
        $oldProcessed = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'old-processed@example.test']),
            [
                'status' => EmailOutbox::STATUS_PROCESSED,
                'processed_at' => now()->subDays(100),
            ],
        );
        $oldCancelled = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'old-cancelled@example.test']),
            [
                'status' => EmailOutbox::STATUS_CANCELLED,
                'cancelled_at' => now()->subDays(100),
            ],
        );
        $pending = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'old-pending@example.test']),
            ['available_at' => now()->subDays(100)],
        );

        $deleted = app(EmailOutboxRetentionService::class)->prune(1, 90);

        $this->assertSame(1, $deleted);
        $this->assertSame(
            1,
            EmailOutbox::query()->whereKey([$oldProcessed->id, $oldCancelled->id])->count(),
        );
        $this->assertNotNull(EmailOutbox::query()->find($pending->id));
    }

    public function test_failure_classifier_distinguishes_provider_and_configuration_errors(): void
    {
        $classifier = app(EmailDeliveryFailureClassifier::class);

        $this->assertSame(
            'transient_provider',
            $classifier->classify(new TransportException('network failure'))->category,
        );
        $this->assertSame(
            'permanent_recipient',
            $classifier->classify(new RfcComplianceException('invalid address'))->category,
        );
        $this->assertSame(
            'transient_provider',
            $classifier->classify(new UnexpectedResponseException('temporary response', 421))->category,
        );
        $this->assertSame(
            'internal',
            $classifier->classify(new RuntimeException('internal failure'))->category,
        );
    }

    public function test_worker_refuses_log_mailers_that_would_expose_signed_urls(): void
    {
        config(['mail.default' => 'log']);
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'no-log-mail@example.test']),
        );

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame('invalid_delivery_configuration', $event->last_error_code);
        $this->assertSame(
            'Mail delivery configuration was rejected; operator action required.',
            $event->error_summary,
        );
    }

    public function test_worker_marks_an_unsupported_outbox_status_as_a_sanitized_failure(): void
    {
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'invalid-status@example.test']),
            ['status' => 'unexpected'],
        );

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame('invalid_outbox_status', $event->last_error_code);
        $this->assertSame('Unsupported email outbox status encountered.', $event->error_summary);
    }

    public function test_status_command_reports_operational_metrics_without_recipient_data(): void
    {
        $this->createEvent(
            User::factory()->unverified()->create(['email' => 'private-pending@example.test']),
        );
        $this->createEvent(
            User::factory()->unverified()->create(['email' => 'private-queued@example.test']),
            [
                'status' => EmailOutbox::STATUS_QUEUED,
                'queued_at' => now()->subMinutes(10),
            ],
        );
        $this->createEvent(
            User::factory()->unverified()->create(['email' => 'private-processing@example.test']),
            [
                'status' => EmailOutbox::STATUS_PROCESSING,
                'lease_expires_at' => now()->subMinute(),
                'lease_token' => 'b47bf1c4-ef6a-4a46-807b-36dc3bb60d57',
            ],
        );

        $this->assertSame(0, Artisan::call('email-outbox:status'));
        $output = Artisan::output();
        $this->assertStringContainsString('Due pending: 1', $output);
        $this->assertStringContainsString('Aged queued (>300s): 1', $output);
        $this->assertStringContainsString('Expired leases: 1', $output);
        $this->assertStringContainsString('Queue jobs: 0', $output);
        $this->assertStringNotContainsString('private-', $output);
    }

    public function test_production_worker_refuses_the_non_delivering_array_mailer(): void
    {
        config([
            'app.env' => 'production',
            'mail.default' => 'array',
        ]);
        Notification::fake();
        $event = $this->createEvent(
            User::factory()->unverified()->create(['email' => 'production-array-mail@example.test']),
        );

        app(EmailOutboxDeliveryService::class)->deliver($event->id);

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame('invalid_delivery_configuration', $event->last_error_code);
        Notification::assertNothingSent();
    }

    private function createEvent(User $user, array $attributes = []): EmailOutbox
    {
        return EmailOutbox::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
            'payload' => ['schema_version' => 1],
            'status' => EmailOutbox::STATUS_PENDING,
            'attempts' => 0,
            'dispatch_attempts' => 0,
            'available_at' => now(),
            'idempotency_key_hash' => hash('sha256', fake()->uuid()),
            'idempotency_key_version' => 1,
        ], $attributes));
    }
}
