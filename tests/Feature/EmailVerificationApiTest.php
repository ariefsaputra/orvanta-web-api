<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\EmailOutboxWriter;
use App\Services\Authentication\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

class EmailVerificationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'test-email-outbox-key-v1-0123456789'],
        ]);
    }

    public function test_registration_hides_existing_email_and_does_not_resend_verification(): void
    {
        $attributes = [
            'name' => 'Ayu Pratama',
            'email' => 'ayu@example.test',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Orvanta Company',
            'device_name' => 'Flutter Android',
        ];

        $firstResponse = $this->postJson('/api/v1/auth/register', $attributes);
        $firstResponse->assertAccepted();

        $user = User::query()->where('email', $attributes['email'])->firstOrFail();
        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseCount('tenant_memberships', 1);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('email_outbox', 1);

        $duplicateResponse = $this->postJson('/api/v1/auth/register', [
            ...$attributes,
            'tenant_name' => 'Uncreated Duplicate Company',
        ]);

        $duplicateResponse->assertAccepted()
            ->assertExactJson($firstResponse->json());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseCount('email_outbox', 1);
    }

    public function test_signed_email_link_requires_explicit_confirmation_and_issues_no_access_token(): void
    {
        $user = User::factory()->unverified()->create();
        $url = app(EmailVerificationService::class)->verificationUrl($user);

        $this->get($url)->assertOk();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->post($url)->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->withToken($url)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->post($url)->assertConflict();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_email_hash_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute(
            'verification.confirmation',
            now()->addMinutes(60),
            ['id' => $user->getKey(), 'hash' => 'invalid-email-hash'],
        );

        $this->post($url)->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_expired_signed_email_link_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $url = app(EmailVerificationService::class)->verificationUrl($user);

        $this->travel(61)->minutes();

        $this->get($url)->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_unverified_login_is_indistinguishable_from_invalid_credentials(): void
    {
        User::factory()->unverified()->create([
            'email' => 'unverified@example.test',
            'password' => 'StrongPassword!123',
        ]);

        $unverified = $this->postJson('/api/v1/auth/login', [
            'email' => 'unverified@example.test',
            'password' => 'StrongPassword!123',
            'device_name' => 'Flutter',
        ]);
        $unknown = $this->postJson('/api/v1/auth/login', [
            'email' => 'unknown@example.test',
            'password' => 'StrongPassword!123',
            'device_name' => 'Flutter',
        ]);

        $unverified->assertUnauthorized()
            ->assertExactJson($unknown->assertUnauthorized()->json());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_verified_user_can_login_and_obtain_an_operational_token(): void
    {
        User::factory()->create([
            'email' => 'verified@example.test',
            'password' => 'StrongPassword!123',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'verified@example.test',
            'password' => 'StrongPassword!123',
            'device_name' => 'Flutter',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.email', 'verified@example.test')
            ->assertJsonMissingPath('data.user.password');
        $this->assertNotEmpty($response->json('data.token'));
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_resend_is_generic_and_only_records_an_event_for_an_unverified_account(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'unverified@example.test']);
        $verifiedUser = User::factory()->create(['email' => 'verified@example.test']);

        $responses = [
            $this->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email]),
            $this->postJson('/api/v1/auth/email/verification-notification', ['email' => $verifiedUser->email]),
            $this->postJson('/api/v1/auth/email/verification-notification', ['email' => 'unknown@example.test']),
        ];

        foreach ($responses as $response) {
            $response->assertAccepted()
                ->assertExactJson(['message' => 'If registration can be completed for this email, verification instructions will be sent.']);
        }

        $this->assertDatabaseCount('email_outbox', 1);
        $this->assertDatabaseHas('email_outbox', [
            'user_id' => $user->id,
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
        ]);
        $this->assertDatabaseMissing('email_outbox', ['user_id' => $verifiedUser->id]);
    }

    public function test_resend_reuses_event_for_the_same_idempotency_key(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'retry@example.test']);
        $key = 'resend-attempt-2026-001';

        foreach (range(1, 2) as $_) {
            $response = $this->withHeader('Idempotency-Key', $key)
                ->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
                ->assertAccepted()
                ->assertExactJson([
                    'message' => 'If registration can be completed for this email, verification instructions will be sent.',
                ]);
            $this->assertStringNotContainsString($key, $response->getContent());
        }

        $this->assertDatabaseCount('email_outbox', 1);
        $event = EmailOutbox::query()->firstOrFail();
        $this->assertSame(1, $event->idempotency_key_version);
        $this->assertNotSame($key, $event->idempotency_key_hash);
        $this->assertSame(['schema_version' => 1], $event->payload);
        $this->assertStringNotContainsString($key, json_encode($event->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_distinct_resend_idempotency_keys_create_distinct_events(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'distinct@example.test']);

        foreach (['resend-a', 'resend-b'] as $key) {
            $this->withHeader('Idempotency-Key', $key)
                ->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
                ->assertAccepted();
        }

        $this->assertDatabaseCount('email_outbox', 2);
        $this->assertSame(
            2,
            EmailOutbox::query()->distinct()->count('idempotency_key_hash'),
        );
    }

    public function test_resend_without_idempotency_key_creates_a_fresh_event_each_time(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'no-key@example.test']);

        foreach (range(1, 2) as $_) {
            $this->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
                ->assertAccepted();
        }

        $this->assertDatabaseCount('email_outbox', 2);
        $this->assertSame(
            2,
            EmailOutbox::query()->distinct()->count('idempotency_key_hash'),
        );
    }

    public function test_resend_checks_prior_hmac_key_versions_for_idempotency(): void
    {
        config([
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'test-email-outbox-key-v1-0123456789'],
        ]);

        $user = User::factory()->unverified()->create(['email' => 'rotated@example.test']);
        $this->withHeader('Idempotency-Key', 'stable-key')
            ->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
            ->assertAccepted();

        config([
            'email_outbox.active_key_version' => 2,
            'email_outbox.keys' => [
                1 => 'test-email-outbox-key-v1-0123456789',
                2 => 'test-email-outbox-key-v2-0123456789',
            ],
        ]);

        $this->withHeader('Idempotency-Key', 'stable-key')
            ->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
            ->assertAccepted();

        $this->assertDatabaseCount('email_outbox', 1);
        $this->assertSame(1, EmailOutbox::query()->firstOrFail()->idempotency_key_version);
    }

    public function test_writer_rejects_missing_empty_short_and_malformed_hmac_keys(): void
    {
        $writer = app(EmailOutboxWriter::class);
        $user = new User;
        $user->setAttribute('id', 123);

        $invalidConfigurations = [
            [
                'configuration' => ['email_outbox.keys' => []],
                'message' => 'The active email outbox idempotency key is not configured.',
            ],
            [
                'configuration' => ['email_outbox.keys' => [1 => '']],
                'message' => 'Email outbox idempotency key configuration is invalid.',
            ],
            [
                'configuration' => ['email_outbox.keys' => [1 => str_repeat('s', 31)]],
                'message' => 'Email outbox idempotency key configuration is invalid.',
            ],
            [
                'configuration' => ['email_outbox.keys' => [1 => 12345678901234567890123456789012]],
                'message' => 'Email outbox idempotency key configuration is invalid.',
            ],
            [
                'configuration' => ['email_outbox.keys' => [0 => str_repeat('s', 32)]],
                'message' => 'Email outbox idempotency key configuration is invalid.',
            ],
            [
                'configuration' => ['email_outbox.keys' => 'malformed-key-map'],
                'message' => 'Email outbox idempotency keys must be configured as a version map.',
            ],
            [
                'configuration' => [
                    'email_outbox.keys' => [
                        1 => 'test-email-outbox-key-v1-0123456789',
                        2 => str_repeat('s', 31),
                    ],
                ],
                'message' => 'Email outbox idempotency key configuration is invalid.',
            ],
        ];

        foreach ($invalidConfigurations as $case) {
            config([
                'email_outbox.active_key_version' => 1,
                'email_outbox.keys' => [1 => 'test-email-outbox-key-v1-0123456789'],
            ]);
            config($case['configuration']);

            try {
                DB::transaction(fn () => $writer->createInitialVerificationEvent($user));
                $this->fail('Invalid HMAC key configuration must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame($case['message'], $exception->getMessage());
            }
        }
    }

    public function test_invalid_idempotency_key_format_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $this->withHeader('Idempotency-Key', 'contains spaces')
            ->postJson('/api/v1/auth/email/verification-notification', ['email' => $user->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseCount('email_outbox', 0);
    }

    public function test_resend_verification_is_rate_limited_per_email(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/v1/auth/email/verification-notification', [
                'email' => 'limited@example.test',
            ])->assertAccepted();
        }

        $this->postJson('/api/v1/auth/email/verification-notification', [
            'email' => 'limited@example.test',
        ])->assertTooManyRequests();
    }

    public function test_unverified_token_cannot_access_tenant_endpoints(): void
    {
        $user = User::factory()->unverified()->create();
        $tenant = Tenant::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'owner']);
        $token = $user->createToken('Unverified device')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/tenants')->assertForbidden();
        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/tenants/current')
            ->assertForbidden();
    }
}
