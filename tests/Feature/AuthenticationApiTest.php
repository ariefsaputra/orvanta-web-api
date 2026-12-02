<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Authentication\AuthenticationService;
use App\Services\Authentication\EmailOutboxWriter;
use App\Services\Authentication\UserAccountStatusService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuthenticationApiTest extends TestCase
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

    public function test_registration_creates_an_unverified_tenant_owner_without_an_access_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ayu Pratama',
            'email' => 'Ayu@example.test',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Orvanta Company',
            'device_name' => 'Flutter Android',
        ]);

        $response->assertAccepted()
            ->assertJsonPath('message', 'If registration can be completed for this email, verification instructions will be sent.')
            ->assertJsonMissingPath('data.token');

        $user = User::query()->where('email', 'ayu@example.test')->firstOrFail();
        $tenant = $user->tenants()->firstOrFail();

        $this->assertTrue(Str::isUuid($tenant->id));
        $this->assertTrue(Hash::check('StrongPassword!123', $user->password));
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('email_outbox', 1);
        $this->assertDatabaseHas('email_outbox', [
            'user_id' => $user->id,
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
            'status' => EmailOutbox::STATUS_PENDING,
        ]);
        $event = EmailOutbox::query()->firstOrFail();
        $this->assertSame(1, $event->idempotency_key_version);
        $this->assertSame(['schema_version' => 1], $event->payload);
    }

    public function test_registration_ignores_a_client_supplied_tenant_id(): void
    {
        $unrelatedTenant = Tenant::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.test',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Budi Company',
            'tenant_id' => $unrelatedTenant->id,
            'device_name' => 'Flutter iOS',
        ]);

        $response->assertAccepted();
        $createdTenantId = User::query()
            ->where('email', 'budi@example.test')
            ->firstOrFail()
            ->tenants()
            ->value('tenants.id');
        $this->assertNotSame($unrelatedTenant->id, $createdTenantId);
        $this->assertDatabaseMissing('tenant_memberships', [
            'tenant_id' => $unrelatedTenant->id,
            'user_id' => User::query()->where('email', 'budi@example.test')->value('id'),
        ]);
    }

    public function test_registration_validation_does_not_create_partial_records(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Citra',
            'email' => 'citra@example.test',
            'password' => 'short',
            'password_confirmation' => 'short',
            'tenant_name' => 'Citra Company',
            'device_name' => 'Mobile',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tenants', 0);
    }

    public function test_outbox_insert_failure_rolls_back_registration_records(): void
    {
        $realWriter = new EmailOutboxWriter;
        $writer = \Mockery::mock(EmailOutboxWriter::class);
        $writer->shouldReceive('createInitialVerificationEvent')
            ->once()
            ->andReturnUsing(function (User $user) use ($realWriter): EmailOutbox {
                $realWriter->createInitialVerificationEvent($user);

                throw new RuntimeException('Simulated failure after outbox insert.');
            });
        $this->app->instance(EmailOutboxWriter::class, $writer);
        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Ayu Pratama',
                'email' => 'rollback@example.test',
                'password' => 'StrongPassword!123',
                'password_confirmation' => 'StrongPassword!123',
                'tenant_name' => 'Rollback Company',
                'device_name' => 'Flutter',
            ]);
            $this->fail('The simulated outbox failure should be raised.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after outbox insert.', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->assertDatabaseCount('email_outbox', 0);
    }

    public function test_registration_payload_contains_only_non_sensitive_metadata(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Ayu Pratama',
            'email' => 'private@example.test',
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Private Company',
            'device_name' => 'Flutter',
        ])->assertAccepted();

        $event = EmailOutbox::query()->firstOrFail();

        $this->assertSame(['schema_version' => 1], $event->payload);
        $this->assertStringNotContainsString('private@example.test', json_encode($event->payload));
        $this->assertStringNotContainsString('StrongPassword!123', json_encode($event->getAttributes()));
    }

    public function test_initial_registration_event_is_idempotent_for_the_same_user(): void
    {
        $user = User::factory()->unverified()->create();
        $writer = app(EmailOutboxWriter::class);

        DB::transaction(function () use ($user, $writer): void {
            $first = $writer->createInitialVerificationEvent($user);
            $second = $writer->createInitialVerificationEvent($user);

            $this->assertSame($first->id, $second->id);
        });

        $this->assertDatabaseCount('email_outbox', 1);
    }

    public function test_login_issues_a_token_and_uses_a_generic_error_for_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'dewi@example.test',
            'password' => 'StrongPassword!123',
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'DEWI@example.test',
            'password' => 'StrongPassword!123',
            'device_name' => 'Login Device',
        ]);

        $login->assertOk()
            ->assertJsonPath('data.user.email', 'dewi@example.test')
            ->assertJsonMissingPath('data.user.password');
        $this->assertNotEmpty($login->json('data.token'));

        $this->postJson('/api/v1/auth/login', [
            'email' => 'dewi@example.test',
            'password' => 'incorrect-password',
            'device_name' => 'Login Device',
        ])->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid credentials.');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'unknown@example.test',
            'password' => 'incorrect-password',
            'device_name' => 'Login Device',
        ])->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid credentials.');
    }

    public function test_disabled_users_cannot_login_or_use_existing_tokens(): void
    {
        $user = User::factory()->create([
            'account_status' => User::ACCOUNT_STATUS_DISABLED,
        ]);
        $tenant = Tenant::factory()->create();
        $user->tenants()->attach($tenant->id, ['role' => 'owner']);
        $token = $user->createToken('Disabled Device')->plainTextToken;

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'Disabled Device',
        ])->assertUnauthorized()
            ->assertExactJson(['message' => 'Invalid credentials.']);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->withToken($token)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/company-profile')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_disabling_an_account_revokes_tokens_and_reactivation_does_not_restore_them(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('Lifecycle Device')->plainTextToken;
        $statusService = app(UserAccountStatusService::class);

        $statusService->disable($user);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'account_status' => User::ACCOUNT_STATUS_DISABLED,
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $statusService->reactivate($user);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_login_checks_a_dummy_password_hash_for_unknown_users(): void
    {
        try {
            app(AuthenticationService::class)->login('warmup@example.test', 'wrong-password', 'Flutter');
            $this->fail('The warm-up login should reject an unknown user.');
        } catch (AuthenticationException) {
        }

        Hash::shouldReceive('check')
            ->once()
            ->with('incorrect-password', \Mockery::type('string'))
            ->andReturnFalse();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'unknown@example.test',
            'password' => 'incorrect-password',
            'device_name' => 'Flutter',
        ])->assertUnauthorized()
            ->assertExactJson(['message' => 'Invalid credentials.']);
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('Flutter')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_personal_access_tokens_expire_after_the_configured_period(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('Flutter')->plainTextToken;

        $this->travel(31)->days();

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_authentication_routes_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'limited@example.test',
                'password' => 'incorrect-password',
                'device_name' => 'Flutter',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'limited@example.test',
            'password' => 'incorrect-password',
            'device_name' => 'Flutter',
        ])->assertTooManyRequests();
    }

    public function test_login_rate_limit_for_an_email_applies_across_different_ips(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($attempt + 1)])
                ->postJson('/api/v1/auth/login', [
                    'email' => 'distributed@example.test',
                    'password' => 'incorrect-password',
                    'device_name' => 'Flutter',
                ])->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'distributed@example.test',
                'password' => 'incorrect-password',
                'device_name' => 'Flutter',
            ])->assertTooManyRequests();
    }

    public function test_registration_attempts_do_not_consume_the_login_email_limit(): void
    {
        User::factory()->create([
            'email' => 'existing@example.test',
            'password' => 'StrongPassword!123',
        ]);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Existing User',
                'email' => 'existing@example.test',
                'password' => 'StrongPassword!123',
                'password_confirmation' => 'StrongPassword!123',
                'tenant_name' => 'Existing Company',
                'device_name' => 'Flutter',
            ])->assertAccepted();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'existing@example.test',
            'password' => 'StrongPassword!123',
            'device_name' => 'Flutter',
        ])->assertOk();
    }

    public function test_authentication_routes_are_also_rate_limited_per_ip(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => "user{$attempt}@example.test",
                'password' => 'incorrect-password',
                'device_name' => 'Flutter',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'another-user@example.test',
            'password' => 'incorrect-password',
            'device_name' => 'Flutter',
        ])->assertTooManyRequests();
    }

    public function test_forwarded_ip_from_an_untrusted_source_is_ignored(): void
    {
        config(['trustedproxy.proxies' => []]);
        $request = Request::create('http://absensi.test/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.20',
        ]);

        $trustedRequest = app(TrustProxies::class)->handle(
            $request,
            fn (Request $request): Request => $request,
        );

        $this->assertSame('192.0.2.10', $trustedRequest->ip());
    }

    public function test_forwarded_ip_is_used_only_when_the_proxy_is_allowlisted(): void
    {
        config(['trustedproxy.proxies' => ['192.0.2.10']]);
        $request = Request::create('http://absensi.test/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.20',
        ]);

        $trustedRequest = app(TrustProxies::class)->handle(
            $request,
            fn (Request $request): Request => $request,
        );

        $this->assertSame('198.51.100.20', $trustedRequest->ip());
    }

    public function test_api_authentication_requires_a_valid_bearer_token(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
}
