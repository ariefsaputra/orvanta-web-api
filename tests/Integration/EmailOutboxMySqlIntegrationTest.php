<?php

namespace Tests\Integration;

use App\Jobs\ProcessEmailOutbox;
use App\Models\EmailOutbox;
use App\Models\User;
use App\Services\Authentication\EmailOutboxDeliveryService;
use App\Services\Authentication\EmailOutboxDispatcher;
use App\Services\Authentication\EmailOutboxQueue;
use App\Services\Authentication\EmailOutboxRecoveryService;
use App\Services\Authentication\EmailOutboxWriter;
use App\Services\Authentication\EmailVerificationDelivery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EmailOutboxMySqlIntegrationTest extends TestCase
{
    private const TEST_DATABASE_PREFIX = 'orvanta_phase14d_it_';

    private const MAILPIT_BASE_URL = 'http://127.0.0.1:8025';

    private const MAILPIT_SMTP_HOST = '127.0.0.1';

    private const MAILPIT_SMTP_PORT = 1025;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORVANTA_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ORVANTA_MYSQL_INTEGRATION=1 to enable disposable MySQL integration tests.');
        }

        $this->assertIsolatedMySqlTarget();
        $this->migrateDisposableDatabase();

        config([
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'phase-1-4d-integration-hmac-key-material-32-bytes'],
            'email_outbox.queue_connection' => 'email-outbox',
            'email_outbox.max_attempts' => 8,
            'email_outbox.lease_seconds' => 90,
            'email_outbox.worker_timeout_seconds' => 45,
            'email_outbox.dispatch.batch_size' => 100,
            'email_outbox.dispatch.backoff_initial_seconds' => 30,
            'email_outbox.dispatch.backoff_max_seconds' => 900,
            'email_outbox.dispatch.alert_after' => 5,
            'email_outbox.retention.terminal_days' => 90,
            'email_outbox.retention.cleanup_enabled' => false,
        ]);
    }

    public function test_mysql_migrations_and_database_queue_are_atomic_and_compatible(): void
    {
        $this->assertMySqlSchema();

        $migration = '2026_11_09_224530_add_queue_job_reference_and_queue_status_index_to_email_outbox_table';
        $migrationPath = database_path('migrations/'.$migration.'.php');
        $this->assertTrue(DB::table('migrations')->where('migration', $migration)->exists());
        $this->assertSame(
            0,
            Artisan::call('migrate:rollback', [
                '--path' => $migrationPath,
                '--realpath' => true,
                '--force' => true,
            ]),
            Artisan::output(),
        );
        $this->assertFalse(Schema::hasColumn('email_outbox', 'queue_job_id'));
        $this->assertSame(0, Artisan::call('migrate', [
            '--path' => $migrationPath,
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
        $this->assertTrue(Schema::hasColumn('email_outbox', 'queue_job_id'));

        $event = $this->createEvent();
        DB::unprepared(
            "CREATE TRIGGER reject_email_outbox_queue_transition BEFORE UPDATE ON email_outbox FOR EACH ROW BEGIN IF NEW.status = 'queued' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated transition failure'; END IF; END",
        );

        try {
            $result = app(EmailOutboxDispatcher::class)->dispatch(1);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS reject_email_outbox_queue_transition');
        }

        $this->assertSame(['dispatched' => 0, 'failed' => 1], $result);
        $this->assertSame(EmailOutbox::STATUS_PENDING, $event->fresh()->status);
        $this->assertNull($event->fresh()->queue_job_id);
        $this->assertSame(1, $event->fresh()->dispatch_attempts);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'email-outbox')->count());
    }

    public function test_parallel_mysql_dispatchers_queue_each_pending_event_once(): void
    {
        $events = collect(range(1, 24))->map(fn (): EmailOutbox => $this->createEvent());
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'email-outbox:dispatch',
            '--limit=24',
        ];
        $first = new Process($command, base_path(), $this->workerEnvironment(), timeout: 60);
        $second = new Process($command, base_path(), $this->workerEnvironment(), timeout: 60);

        $first->start();
        $second->start();
        $first->wait();
        $second->wait();

        $this->assertSame(0, $first->getExitCode(), $first->getOutput().$first->getErrorOutput());
        $this->assertSame(0, $second->getExitCode(), $second->getOutput().$second->getErrorOutput());
        $this->assertSame(24, DB::table('jobs')->where('queue', 'email-outbox')->count());
        $this->assertSame(24, EmailOutbox::query()->where('status', EmailOutbox::STATUS_QUEUED)->count());
        $this->assertSame(
            24,
            EmailOutbox::query()->whereIn('id', $events->pluck('id'))->distinct()->count('queue_job_id'),
        );
    }

    public function test_duplicate_idempotency_insert_is_recovered_after_repeatable_read_conflict(): void
    {
        $isolation = DB::selectOne('SELECT @@transaction_isolation AS isolation')->isolation;
        $this->assertSame('REPEATABLE-READ', strtoupper((string) $isolation));

        $user = User::factory()->unverified()->create();
        $connectionName = 'mysql_idempotency_race';
        config(['database.connections.'.$connectionName => config('database.connections.mysql')]);
        DB::purge($connectionName);
        $secondConnection = DB::connection($connectionName);
        $secondConnection->beginTransaction();

        try {
            $this->assertNull(
                $secondConnection->table('email_outbox')
                    ->where('user_id', $user->getKey())
                    ->where('event_type', EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED)
                    ->first(),
            );

            DB::transaction(
                fn (): EmailOutbox => app(EmailOutboxWriter::class)
                    ->createResendVerificationEvent($user, 'same-request-key'),
            );

            DB::setDefaultConnection($connectionName);
            $existing = app(EmailOutboxWriter::class)
                ->createResendVerificationEvent($user, 'same-request-key');
            $secondConnection->commit();
        } finally {
            DB::setDefaultConnection('mysql');

            if ($secondConnection->transactionLevel() > 0) {
                $secondConnection->rollBack();
            }

            DB::purge($connectionName);
        }

        $this->assertSame(1, EmailOutbox::query()->count());
        $this->assertSame(
            DB::table('email_outbox')->where('user_id', $user->getKey())->value('id'),
            $existing->getKey(),
        );
    }

    public function test_mysql_recovery_and_fencing_reject_stale_worker_updates(): void
    {
        $event = $this->createEvent([
            'status' => EmailOutbox::STATUS_PROCESSING,
            'attempts' => 1,
            'processing_started_at' => now()->subMinutes(2),
            'lease_expires_at' => now()->subMinute(),
            'lease_token' => (string) Str::uuid(),
        ]);

        $result = app(EmailOutboxRecoveryService::class)->recover(10);

        $this->assertSame(['requeued' => 1, 'failed' => 0], $result);
        $event->refresh();
        $this->assertSame(
            EmailOutbox::STATUS_PENDING,
            $event->status,
            "{$event->last_error_code}: {$event->error_summary}",
        );
        $this->assertNull($event->lease_token);

        $staleEvent = $this->createEvent();
        $newLeaseToken = (string) Str::uuid();
        $delivery = \Mockery::mock(EmailVerificationDelivery::class);
        $delivery->shouldReceive('send')->once()->andReturnUsing(
            function () use ($newLeaseToken, $staleEvent): void {
                DB::connection()->table('email_outbox')
                    ->where('id', $staleEvent->getKey())
                    ->update(['lease_token' => $newLeaseToken]);
            },
        );
        $this->app->instance(EmailVerificationDelivery::class, $delivery);

        app(EmailOutboxDeliveryService::class)->deliver($staleEvent->getKey());

        $staleEvent->refresh();
        $this->assertSame(EmailOutbox::STATUS_PROCESSING, $staleEvent->status);
        $this->assertSame($newLeaseToken, $staleEvent->lease_token);
    }

    public function test_mysql_persists_retryable_and_permanent_delivery_failures(): void
    {
        $event = $this->createEvent();
        $transientSender = \Mockery::mock(EmailVerificationDelivery::class);
        $transientSender->shouldReceive('send')->once()->andThrow(
            new TransportException('private recipient and provider response'),
        );
        $this->app->instance(EmailVerificationDelivery::class, $transientSender);
        $startedAt = now();

        app(EmailOutboxDeliveryService::class)->deliver($event->getKey());

        $event->refresh();
        $this->assertSame(
            EmailOutbox::STATUS_PENDING,
            $event->status,
            "{$event->last_error_code}: {$event->error_summary}",
        );
        $this->assertSame('transport_failure', $event->last_error_code);
        $this->assertGreaterThanOrEqual($startedAt->timestamp, $event->available_at->timestamp);
        $this->assertLessThanOrEqual(
            $startedAt->copy()->addSeconds(31)->timestamp,
            $event->available_at->timestamp,
        );
        $this->assertStringNotContainsString('private', (string) $event->error_summary);

        $event->forceFill(['available_at' => now()])->save();
        $permanentSender = \Mockery::mock(EmailVerificationDelivery::class);
        $permanentSender->shouldReceive('send')->once()->andThrow(
            new RfcComplianceException('private address detail'),
        );
        $this->app->instance(EmailVerificationDelivery::class, $permanentSender);
        app(EmailOutboxDeliveryService::class)->deliver($event->getKey());

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_FAILED, $event->status);
        $this->assertSame('invalid_recipient_address', $event->last_error_code);
        $this->assertSame(2, $event->attempts);
        $this->assertStringNotContainsString('private', (string) $event->error_summary);
    }

    public function test_real_queue_worker_delivers_to_mailpit_and_requires_post_confirmation(): void
    {
        $mailpitInfo = Http::timeout(5)->get(self::MAILPIT_BASE_URL.'/api/v1/info')->throw()->json();
        $this->assertNotEmpty($mailpitInfo['Version'] ?? $mailpitInfo['version'] ?? null);

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => self::MAILPIT_SMTP_HOST,
            'mail.mailers.smtp.port' => self::MAILPIT_SMTP_PORT,
            'mail.mailers.smtp.timeout' => 15,
            'app.url' => 'http://absensi.test',
        ]);

        $email = 'phase14d-'.Str::uuid().'@example.test';
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Outbox Integration',
            'email' => $email,
            'password' => 'StrongPassword!123',
            'password_confirmation' => 'StrongPassword!123',
            'tenant_name' => 'Disposable Integration Tenant',
            'device_name' => 'Integration Test',
        ]);

        $response->assertAccepted();
        $this->assertStringNotContainsString('token', strtolower($response->getContent()));
        $event = EmailOutbox::query()->firstOrFail();
        $this->assertSame(['schema_version' => 1], $event->payload);

        $this->assertSame(
            ['dispatched' => 1, 'failed' => 0],
            app(EmailOutboxDispatcher::class)->dispatch(1),
        );
        $event->refresh();
        $job = DB::table('jobs')->where('id', $event->queue_job_id)->first();
        $this->assertNotNull($job);
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $serializedCommand = $payload['data']['command'];
        $this->assertStringNotContainsString($email, $serializedCommand);
        $this->assertStringNotContainsString('http', strtolower($serializedCommand));
        $this->assertStringNotContainsString('password', strtolower($serializedCommand));
        $this->assertSame(['outboxId'], array_keys(
            get_object_vars(unserialize($serializedCommand, ['allowed_classes' => [ProcessEmailOutbox::class]])),
        ));

        $user = User::query()->where('email', $email)->firstOrFail();
        $token = $user->createToken('mailpit integration')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/tenants')->assertForbidden();

        $worker = new Process(
            [
                PHP_BINARY,
                base_path('artisan'),
                'queue:work',
                'email-outbox',
                '--queue=email-outbox',
                '--once',
                '--timeout=45',
                '--tries=0',
            ],
            base_path(),
            $this->workerEnvironment(true),
            timeout: 60,
        );
        $worker->run();
        $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());

        $event->refresh();
        $this->assertSame(EmailOutbox::STATUS_PROCESSED, $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'email-outbox')->count());
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $message = $this->waitForMailpitMessage($email);
        $body = html_entity_decode(
            (string) ($message['HTML'] ?? '')."\n".(string) ($message['Text'] ?? ''),
            ENT_QUOTES | ENT_HTML5,
        );
        $this->assertMatchesRegularExpression('~This link expires in 60 minutes~i', $body);
        $this->assertMatchesRegularExpression('~href=["\']([^"\']+/email/verify/[^"\']+)["\']~i', $body);
        preg_match('~href=["\']([^"\']+/email/verify/[^"\']+)["\']~i', $body, $matches);
        $verificationUrl = $matches[1] ?? '';
        $this->assertNotSame('', $verificationUrl);
        $this->assertTrue(URL::hasValidSignature(Request::create($verificationUrl)));

        $query = [];
        parse_str((string) parse_url($verificationUrl, PHP_URL_QUERY), $query);
        $this->assertGreaterThan(now()->addMinutes(59)->timestamp, (int) $query['expires']);
        $this->assertLessThanOrEqual(now()->addMinutes(61)->timestamp, (int) $query['expires']);

        $this->get($verificationUrl)->assertOk();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $confirmation = $this->post($verificationUrl);
        $this->assertSame(200, $confirmation->status(), $confirmation->getContent());
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/tenants')->assertOk();
        $this->post($verificationUrl)->assertConflict();

        app(EmailOutboxQueue::class)->connection()->push(new ProcessEmailOutbox($event->getKey()));
        $duplicateWorker = new Process(
            [
                PHP_BINARY,
                base_path('artisan'),
                'queue:work',
                'email-outbox',
                '--queue=email-outbox',
                '--once',
                '--timeout=45',
                '--tries=0',
            ],
            base_path(),
            $this->workerEnvironment(true),
            timeout: 60,
        );
        $duplicateWorker->run();
        $this->assertSame(0, $duplicateWorker->getExitCode(), $duplicateWorker->getErrorOutput());
        $this->assertSame(1, $this->mailpitMessagesFor($email));

        $storedOutbox = json_encode($event->fresh()->getAttributes(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($email, $storedOutbox);
        $this->assertStringNotContainsString($verificationUrl, $storedOutbox);
    }

    private function assertIsolatedMySqlTarget(): void
    {
        $database = config('database.connections.mysql');
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('mysql', $database['driver']);
        $this->assertSame('127.0.0.1', $database['host']);
        $this->assertSame('3307', (string) $database['port']);
        $this->assertStringStartsWith(self::TEST_DATABASE_PREFIX, (string) $database['database']);
        $this->assertSame('', (string) ($database['url'] ?? ''));
        $this->assertNotSame('3306', (string) $database['port']);

        $identity = DB::selectOne(
            'SELECT VERSION() AS server_version, DATABASE() AS selected_database, @@hostname AS server_hostname, @@port AS server_port, CURRENT_USER() AS authenticated_as',
        );
        $this->assertSame($database['database'], $identity->selected_database);
        $this->assertSame(3307, (int) $identity->server_port);
        $this->assertStringStartsWith('8.4.', (string) $identity->server_version);
        $this->assertSame(
            (string) $database['username'].'@127.0.0.1',
            $identity->authenticated_as,
        );

        $guard = getenv('ORVANTA_MYSQL_TEST_GUARD');
        $this->assertIsString($guard);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $guard);
        $this->assertSame(
            $guard,
            DB::table('orvanta_mysql_test_guard')->value('guard_value'),
            'Disposable database guard did not match; migrations were not run.',
        );
    }

    private function migrateDisposableDatabase(): void
    {
        $exitCode = Artisan::call('migrate:fresh', ['--force' => true]);
        $this->assertSame(0, $exitCode, Artisan::output());

        DB::statement(
            'CREATE TABLE IF NOT EXISTS orvanta_mysql_test_guard (guard_value CHAR(64) PRIMARY KEY) ENGINE=InnoDB',
        );
        DB::table('orvanta_mysql_test_guard')->delete();
        DB::table('orvanta_mysql_test_guard')->insert([
            'guard_value' => getenv('ORVANTA_MYSQL_TEST_GUARD'),
        ]);
    }

    private function assertMySqlSchema(): void
    {
        $engine = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'email_outbox')
            ->value('ENGINE');
        $this->assertSame('InnoDB', $engine);

        $columns = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'email_outbox')
            ->get(['COLUMN_NAME as column_name', 'COLUMN_TYPE as column_type'])
            ->keyBy('column_name');
        $this->assertSame('char(36)', strtolower($columns['id']->column_type));
        $this->assertSame('bigint unsigned', strtolower($columns['user_id']->column_type));
        $this->assertSame('bigint unsigned', strtolower($columns['queue_job_id']->column_type));

        $userIdType = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'users')
            ->where('COLUMN_NAME', 'id')
            ->value('COLUMN_TYPE');
        $jobIdType = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'jobs')
            ->where('COLUMN_NAME', 'id')
            ->value('COLUMN_TYPE');
        $this->assertSame('bigint unsigned', strtolower($userIdType));
        $this->assertSame('bigint unsigned', strtolower($jobIdType));

        $indexes = collect(DB::select('SHOW INDEX FROM email_outbox'))
            ->pluck('Key_name')
            ->unique()
            ->all();
        $this->assertContains('email_outbox_status_available_id_index', $indexes);
        $this->assertContains('email_outbox_status_lease_expires_id_index', $indexes);
        $this->assertContains('email_outbox_status_queued_id_index', $indexes);
        $this->assertContains('email_outbox_idem_version_hash_unique', $indexes);

        $foreignKey = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'email_outbox')
            ->where('CONSTRAINT_NAME', 'email_outbox_user_id_foreign')
            ->first(['REFERENCED_TABLE_NAME as referenced_table', 'DELETE_RULE as delete_rule']);
        $this->assertNotNull($foreignKey);
        $this->assertSame('users', $foreignKey->referenced_table);
        $this->assertSame('CASCADE', $foreignKey->delete_rule);
        $this->assertTrue(app(EmailOutboxQueue::class)->connection()->getDatabase() === DB::connection());
    }

    private function createEvent(array $attributes = []): EmailOutbox
    {
        $user = User::factory()->unverified()->create();

        return EmailOutbox::query()->create(array_merge([
            'user_id' => $user->getKey(),
            'event_type' => EmailOutbox::EVENT_EMAIL_VERIFICATION_REQUESTED,
            'payload' => ['schema_version' => 1],
            'status' => EmailOutbox::STATUS_PENDING,
            'attempts' => 0,
            'dispatch_attempts' => 0,
            'available_at' => now(),
            'idempotency_key_hash' => hash('sha256', (string) Str::uuid()),
            'idempotency_key_version' => 1,
        ], $attributes));
    }

    /**
     * @return array<string, string>
     */
    private function workerEnvironment(bool $useMailpit = false): array
    {
        $database = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) ($database['password'] ?? ''),
            'DB_URL' => '',
            'DB_QUEUE_CONNECTION' => 'mysql',
            'QUEUE_CONNECTION' => 'database',
            'EMAIL_OUTBOX_QUEUE_CONNECTION' => 'email-outbox',
            'EMAIL_OUTBOX_QUEUE' => 'email-outbox',
            'EMAIL_OUTBOX_IDEMPOTENCY_ACTIVE_KEY_VERSION' => '1',
            'EMAIL_OUTBOX_IDEMPOTENCY_KEYS' => json_encode(
                [1 => 'phase-1-4d-integration-hmac-key-material-32-bytes'],
                JSON_THROW_ON_ERROR,
            ),
            'EMAIL_OUTBOX_WORKER_TIMEOUT' => '45',
        ];

        if ($useMailpit) {
            $environment += [
                'MAIL_MAILER' => 'smtp',
                'MAIL_HOST' => self::MAILPIT_SMTP_HOST,
                'MAIL_PORT' => (string) self::MAILPIT_SMTP_PORT,
                'MAIL_TIMEOUT' => '15',
            ];
        }

        return $environment;
    }

    /**
     * @return array<string, mixed>
     */
    private function waitForMailpitMessage(string $email): array
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $messages = Http::timeout(5)
                ->get(self::MAILPIT_BASE_URL.'/api/v1/messages', ['limit' => 100])
                ->throw()
                ->json('messages', []);

            foreach ($messages as $message) {
                foreach ($message['To'] ?? $message['to'] ?? [] as $recipient) {
                    $address = (string) ($recipient['Address'] ?? $recipient['address'] ?? '');

                    if (strcasecmp($address, $email) === 0) {
                        $id = (string) ($message['ID'] ?? $message['id'] ?? '');

                        return Http::timeout(5)
                            ->get(self::MAILPIT_BASE_URL.'/api/v1/message/'.rawurlencode($id))
                            ->throw()
                            ->json();
                    }
                }
            }

            usleep(250_000);
        }

        $this->fail('Mailpit did not receive the verification email.');
    }

    private function mailpitMessagesFor(string $email): int
    {
        $messages = Http::timeout(5)
            ->get(self::MAILPIT_BASE_URL.'/api/v1/messages', ['limit' => 100])
            ->throw()
            ->json('messages', []);

        return collect($messages)->filter(function (array $message) use ($email): bool {
            foreach ($message['To'] ?? $message['to'] ?? [] as $recipient) {
                if (strcasecmp((string) ($recipient['Address'] ?? $recipient['address'] ?? ''), $email) === 0) {
                    return true;
                }
            }

            return false;
        })->count();
    }
}
