<?php

namespace Tests\Integration;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationOutbox;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EmployeeInvitationNotification;
use App\Services\Authentication\EmployeeInvitationCapability;
use App\Services\Authentication\EmployeeInvitationOutboxDeliveryService;
use App\Services\Authentication\EmployeeInvitationService;
use App\Services\Authentication\EmployeeUserLinkService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class EmployeeInvitationMySqlIntegrationTest extends TestCase
{
    private const TEST_DATABASE_PREFIX = 'orvanta_phase14d_it_';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORVANTA_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ORVANTA_MYSQL_INTEGRATION=1 to enable disposable MySQL integration tests.');
        }

        $this->assertIsolatedMySqlTarget();
        $this->migrateDisposableDatabase();
        config([
            'employee_invitations.digest_active_key_version' => 1,
            'employee_invitations.digest_keys' => [1 => 'mysql-invitation-digest-key-material-v1-32-bytes'],
            'employee_invitations.signing_active_key_version' => 1,
            'employee_invitations.signing_keys' => [1 => 'mysql-invitation-signing-key-material-v1-32-bytes'],
            'employee_invitations.link_base_url' => 'https://mobile.example.test/invitations',
            'email_outbox.active_key_version' => 1,
            'email_outbox.keys' => [1 => 'mysql-email-outbox-idempotency-key-material-v1'],
            'email_outbox.queue_connection' => 'email-outbox',
            'email_outbox.queue' => 'email-outbox',
        ]);
    }

    public function test_mysql_migrations_create_generated_unique_keys_and_tenant_aware_relations(): void
    {
        $this->assertSame('InnoDB', DB::table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'employee_invitations')
            ->value('ENGINE'));
        $this->assertSame('InnoDB', DB::table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'employee_user_links')
            ->value('ENGINE'));

        $generatedColumns = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', ['employee_invitations', 'employee_user_links'])
            ->whereIn('COLUMN_NAME', [
                'pending_employee_id',
                'active_employee_id',
                'active_user_id',
            ])
            ->where('EXTRA', 'STORED GENERATED')
            ->pluck('COLUMN_NAME')
            ->all();

        $this->assertEqualsCanonicalizing(
            ['pending_employee_id', 'active_employee_id', 'active_user_id'],
            $generatedColumns,
        );
        $this->assertTrue(Schema::hasTable('employee_invitation_outbox'));
        $this->assertTrue(Schema::hasTable('employee_invitation_events'));

        $nullableColumns = DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', ['employee_invitations', 'employee_user_links'])
            ->whereIn('COLUMN_NAME', [
                'claimed_user_id',
                'accepted_at',
                'cancelled_at',
                'effective_to',
                'revoked_at',
                'active_employee_id',
                'active_user_id',
            ])
            ->pluck('IS_NULLABLE', 'COLUMN_NAME')
            ->all();

        $this->assertEqualsCanonicalizing([
            'claimed_user_id',
            'accepted_at',
            'cancelled_at',
            'effective_to',
            'revoked_at',
            'active_employee_id',
            'active_user_id',
        ], array_keys($nullableColumns));

        foreach (array_keys($nullableColumns) as $column) {
            $this->assertSame('YES', $nullableColumns[$column], "{$column} must remain nullable.");
        }

        $uniqueIndexes = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('NON_UNIQUE', 0)
            ->whereIn('TABLE_NAME', [
                'employee_invitations',
                'employee_invitation_outbox',
                'employee_user_links',
            ])
            ->pluck('INDEX_NAME')
            ->all();
        $this->assertContains('employee_invitations_pending_employee_unique', $uniqueIndexes);
        $this->assertContains('employee_invitation_outbox_delivery_unique', $uniqueIndexes);
        $this->assertContains('employee_user_links_active_employee_unique', $uniqueIndexes);
        $this->assertContains('employee_user_links_active_user_unique', $uniqueIndexes);
        $foreignKeys = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->whereIn('TABLE_NAME', [
                'employee_invitations',
                'employee_invitation_events',
                'employee_invitation_outbox',
                'employee_user_links',
            ])
            ->pluck('CONSTRAINT_NAME')
            ->all();
        $this->assertContains('employee_invitations_employee_tenant_fk', $foreignKeys);
        $this->assertContains('employee_invitations_inviter_member_fk', $foreignKeys);
        $this->assertContains('employee_invitations_claimed_member_fk', $foreignKeys);
        $this->assertContains('employee_invitation_outbox_invitation_fk', $foreignKeys);
        $this->assertContains('employee_user_links_membership_fk', $foreignKeys);
        $this->assertSame('REPEATABLE-READ', DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level);

        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $firstUser = $this->createMember($tenant, 'employee');
        $secondUser = $this->createMember($tenant, 'employee');
        $this->createActiveLink($tenant, $employee, $firstUser, $owner);

        $this->assertConstraintViolation(
            fn () => $this->createActiveLink($tenant, $employee, $secondUser, $owner),
            'employee_user_links_active_employee_unique',
        );

        $otherEmployee = Employee::factory()->forTenant($tenant)->create();
        $this->assertConstraintViolation(
            fn () => $this->createActiveLink($tenant, $otherEmployee, $firstUser, $owner),
            'employee_user_links_active_user_unique',
        );
    }

    public function test_mysql_rejects_cross_tenant_links_claimants_and_duplicate_pending_invitations(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $foreignTenant = Tenant::factory()->create();
        $foreignUser = $this->createMember($foreignTenant, 'employee');

        $this->assertConstraintViolation(
            fn () => $this->createActiveLink($tenant, $employee, $foreignUser, $owner),
            'employee_user_links_membership_fk',
        );

        $invitationId = (string) Str::uuid();
        $this->createInvitationRow($invitationId, $tenant, $employee, $owner);

        $this->assertConstraintViolation(
            fn () => DB::table('employee_invitations')
                ->where('id', $invitationId)
                ->update(['claimed_user_id' => $foreignUser->getKey()]),
            'employee_invitations_claimed_member_fk',
        );

        $this->assertConstraintViolation(
            fn () => $this->createInvitationRow((string) Str::uuid(), $tenant, $employee, $owner),
            'employee_invitations_pending_employee_unique',
        );
    }

    public function test_mysql_phase_three_migrations_rollback_reapply_and_guard_historical_rows(): void
    {
        $invitationMigration = 'database/migrations/2026_11_12_060600_create_employee_invitation_tables.php';
        $linkMigration = 'database/migrations/2026_11_12_060601_create_employee_user_links_table.php';

        $linkBatch = $this->isolateMigrationBatch($linkMigration);
        $this->runMigrationPath(
            'migrate:rollback',
            $linkMigration,
            0,
            ['--batch' => $linkBatch],
        );
        $this->assertFalse(Schema::hasTable('employee_user_links'));
        $invitationBatch = $this->isolateMigrationBatch($invitationMigration);
        $this->runMigrationPath(
            'migrate:rollback',
            $invitationMigration,
            0,
            ['--batch' => $invitationBatch],
        );
        $this->assertFalse(Schema::hasTable('employee_invitations'));
        $this->assertFalse(Schema::hasTable('employee_invitation_events'));
        $this->assertFalse(Schema::hasTable('employee_invitation_outbox'));

        $this->runMigrationPath('migrate', $invitationMigration, 0);
        $this->runMigrationPath('migrate', $linkMigration, 0);
        $this->assertTrue(Schema::hasTable('employee_invitations'));
        $this->assertTrue(Schema::hasTable('employee_invitation_events'));
        $this->assertTrue(Schema::hasTable('employee_invitation_outbox'));
        $this->assertTrue(Schema::hasTable('employee_user_links'));

        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $this->createInvitationRow((string) Str::uuid(), $tenant, $employee, $owner);

        $this->assertMigrationPathRefused(
            'migrate:rollback',
            $invitationMigration,
            'Cannot roll back employee invitations while delivery, audit, or invitation history exists.',
        );
        $this->assertTrue(Schema::hasTable('employee_invitations'));
        $this->assertTrue(Schema::hasTable('employee_invitation_events'));
        $this->assertTrue(Schema::hasTable('employee_invitation_outbox'));

        $user = $this->createMember($tenant, 'employee');
        $this->createActiveLink($tenant, $employee, $user, $owner);
        $this->assertMigrationPathRefused(
            'migrate:rollback',
            $linkMigration,
            'Cannot roll back employee account links while link history exists.',
        );
        $this->assertTrue(Schema::hasTable('employee_user_links'));
        $this->assertSame(1, DB::table('employee_user_links')->count());
    }

    public function test_mysql_account_and_membership_status_rollback_guard_keeps_security_history(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $member = $this->createMember($tenant, 'employee');
        $revokedAt = now();

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $member->getKey())
            ->update([
                'status' => 'revoked',
                'revoked_at' => $revokedAt,
                'revoked_by_user_id' => $owner->getKey(),
            ]);

        $disabledUser = User::factory()->create();
        DB::table('users')
            ->where('id', $disabledUser->getKey())
            ->update(['account_status' => 'disabled']);

        $this->assertMigrationPathRefused(
            'migrate:rollback',
            'database/migrations/2026_11_12_054051_add_account_and_membership_status_columns.php',
            'Cannot roll back account and membership statuses while non-active state history exists.',
        );
        $this->assertSame('revoked', DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $member->getKey())
            ->value('status'));
        $this->assertSame('disabled', DB::table('users')
            ->where('id', $disabledUser->getKey())
            ->value('account_status'));
        $this->assertTrue(Schema::hasColumn('tenant_memberships', 'revoked_at'));
        $this->assertTrue(Schema::hasColumn('users', 'account_status'));
    }

    public function test_mysql_serializes_two_concurrent_acceptances_to_one_active_link(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'email' => 'concurrent-accept@example.test',
        ]);
        $claimant = User::factory()->create([
            'email' => $employee->email,
            'email_verified_at' => now(),
        ]);
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        $token = app(EmployeeInvitationCapability::class)->issue($invitation);

        $processes = $this->concurrentInvitationProcesses(
            $tenant,
            $employee,
            $invitation,
            $claimant,
            'accept',
            $token,
        );

        $this->assertSame(
            0,
            $processes[0]->getExitCode(),
            $processes[0]->getErrorOutput().$processes[0]->getOutput(),
        );
        $this->assertSame(
            0,
            $processes[1]->getExitCode(),
            $processes[1]->getErrorOutput().$processes[1]->getOutput(),
        );
        $this->assertStringContainsString('RESULT:ACCEPTED', $processes[0]->getOutput());
        $this->assertStringContainsString('RESULT:ACCEPTED', $processes[1]->getOutput());
        $this->assertSame(EmployeeInvitation::STATUS_ACCEPTED, $invitation->fresh()->status);
        $this->assertSame(1, DB::table('employee_user_links')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->count());
    }

    public function test_mysql_serializes_parallel_resends_against_the_employee_cooldown(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create([
            'email' => 'concurrent-resend@example.test',
        ]);
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        DB::table('employee_invitation_events')
            ->where('invitation_id', $invitation->getKey())
            ->where('event_type', 'delivery_intent')
            ->update(['occurred_at' => now()->subSeconds(61)]);

        $processes = $this->concurrentInvitationProcesses(
            $tenant,
            $employee,
            $invitation,
            $owner,
            'resend',
        );
        $output = $processes[0]->getOutput().$processes[1]->getOutput();

        $this->assertEqualsCanonicalizing(
            [0, 2],
            [$processes[0]->getExitCode(), $processes[1]->getExitCode()],
        );
        $this->assertSame(1, substr_count($output, 'RESULT:RESEND'));
        $this->assertSame(1, substr_count($output, 'RESULT:INVITATION_RESEND_COOLDOWN'));
        $this->assertSame(2, $invitation->fresh()->token_version);
        $this->assertSame(2, DB::table('employee_invitation_events')
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->count());
    }

    public function test_mysql_serializes_two_invitation_creates_for_the_same_employee(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $worker = [
            'action' => 'create',
            'tenant_id' => (string) $tenant->getKey(),
            'employee_id' => (string) $employee->getKey(),
            'actor_id' => (string) $owner->getKey(),
        ];

        $processes = $this->runConcurrentInvitationWorkers(
            [$worker, $worker],
            [(string) $employee->getKey()],
        );
        $output = $processes[0]->getOutput().$processes[1]->getOutput();

        $this->assertEqualsCanonicalizing(
            [0, 2],
            [$processes[0]->getExitCode(), $processes[1]->getExitCode()],
        );
        $this->assertSame(1, substr_count($output, 'RESULT:CREATED'));
        $this->assertSame(1, substr_count($output, 'RESULT:CONFLICT'));
        $this->assertSame(1, DB::table('employee_invitations')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('status', EmployeeInvitation::STATUS_PENDING)
            ->count());
        $this->assertSame(1, DB::table('employee_invitation_outbox')
            ->where('tenant_id', $tenant->getKey())
            ->where('status', EmployeeInvitationOutbox::STATUS_PENDING)
            ->count());
        $this->assertSame(1, DB::table('employee_invitation_events')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->count());
    }

    public function test_mysql_serializes_two_employees_trying_to_link_the_same_user(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $email = 'shared-claimant@example.test';
        $employees = [
            Employee::factory()->forTenant($tenant)->create(['email' => $email]),
            Employee::factory()->forTenant($tenant)->create(['email' => $email]),
        ];
        $claimant = User::factory()->create([
            'email' => $email,
            'email_verified_at' => now(),
        ]);
        $invitations = [
            app(EmployeeInvitationService::class)->create($tenant, (string) $employees[0]->getKey(), $owner),
            app(EmployeeInvitationService::class)->create($tenant, (string) $employees[1]->getKey(), $owner),
        ];
        $workers = [];

        foreach ($employees as $index => $employee) {
            $workers[] = [
                'action' => 'accept',
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $employee->getKey(),
                'invitation_id' => (string) $invitations[$index]->getKey(),
                'actor_id' => (string) $claimant->getKey(),
                'token' => app(EmployeeInvitationCapability::class)->issue($invitations[$index]),
            ];
        }

        $processes = $this->runConcurrentInvitationWorkers(
            $workers,
            array_map(fn (Employee $employee): string => (string) $employee->getKey(), $employees),
        );
        $output = $processes[0]->getOutput().$processes[1]->getOutput();

        $this->assertEqualsCanonicalizing(
            [0, 2],
            [$processes[0]->getExitCode(), $processes[1]->getExitCode()],
        );
        $this->assertSame(1, substr_count($output, 'RESULT:ACCEPTED'));
        $this->assertSame(1, substr_count($output, 'RESULT:EMPLOYEE_ACCOUNT_ALREADY_LINKED'));
        $this->assertSame(1, DB::table('employee_user_links')
            ->where('tenant_id', $tenant->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->count());
        $this->assertSame(1, DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $claimant->getKey())
            ->where('role', 'employee')
            ->where('status', 'active')
            ->count());
        $this->assertSame(1, DB::table('employee_invitations')
            ->where('tenant_id', $tenant->getKey())
            ->where('status', EmployeeInvitation::STATUS_ACCEPTED)
            ->count());
        $this->assertSame(1, DB::table('employee_invitations')
            ->where('tenant_id', $tenant->getKey())
            ->where('status', EmployeeInvitation::STATUS_PENDING)
            ->count());
    }

    public function test_mysql_serializes_resend_against_acceptance_and_cancellation(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $claimant = User::factory()->create([
            'email' => $employee->email,
            'email_verified_at' => now(),
        ]);
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        $oldToken = app(EmployeeInvitationCapability::class)->issue($invitation);
        $this->ageLatestDeliveryIntent($invitation);

        $processes = $this->runConcurrentInvitationWorkers([
            [
                'action' => 'resend',
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $employee->getKey(),
                'invitation_id' => (string) $invitation->getKey(),
                'actor_id' => (string) $owner->getKey(),
            ],
            [
                'action' => 'accept',
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $employee->getKey(),
                'invitation_id' => (string) $invitation->getKey(),
                'actor_id' => (string) $claimant->getKey(),
                'token' => $oldToken,
            ],
        ], [(string) $employee->getKey()]);
        $output = $processes[0]->getOutput().$processes[1]->getOutput();

        $this->assertEqualsCanonicalizing(
            [0, 2],
            [$processes[0]->getExitCode(), $processes[1]->getExitCode()],
        );
        $this->assertSame(
            1,
            substr_count($output, 'RESULT:RESEND') + substr_count($output, 'RESULT:ACCEPTED'),
        );

        $invitation->refresh();
        if ($invitation->status === EmployeeInvitation::STATUS_ACCEPTED) {
            $this->assertSame(1, $invitation->token_version);
            $this->assertSame(1, DB::table('employee_user_links')
                ->where('tenant_id', $tenant->getKey())
                ->where('employee_id', $employee->getKey())
                ->whereNull('revoked_at')
                ->whereNull('effective_to')
                ->count());
        } else {
            $this->assertSame(EmployeeInvitation::STATUS_PENDING, $invitation->status);
            $this->assertSame(2, $invitation->token_version);
            $this->assertSame(0, DB::table('employee_user_links')
                ->where('tenant_id', $tenant->getKey())
                ->where('employee_id', $employee->getKey())
                ->count());
            $this->assertSame(1, DB::table('employee_invitation_outbox')
                ->where('invitation_id', $invitation->getKey())
                ->where('delivery_version', 2)
                ->where('status', EmployeeInvitationOutbox::STATUS_PENDING)
                ->count());
        }

        $secondEmployee = Employee::factory()->forTenant($tenant)->create();
        $secondInvitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $secondEmployee->getKey(),
            $owner,
        );
        $this->ageLatestDeliveryIntent($secondInvitation);
        $cancelProcesses = $this->runConcurrentInvitationWorkers([
            [
                'action' => 'resend',
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $secondEmployee->getKey(),
                'invitation_id' => (string) $secondInvitation->getKey(),
                'actor_id' => (string) $owner->getKey(),
            ],
            [
                'action' => 'cancel',
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $secondEmployee->getKey(),
                'invitation_id' => (string) $secondInvitation->getKey(),
                'actor_id' => (string) $owner->getKey(),
            ],
        ], [(string) $secondEmployee->getKey()]);
        $cancelOutput = $cancelProcesses[0]->getOutput().$cancelProcesses[1]->getOutput();

        $cancelExitCodes = [$cancelProcesses[0]->getExitCode(), $cancelProcesses[1]->getExitCode()];
        sort($cancelExitCodes);
        $this->assertContains($cancelExitCodes, [[0, 0], [0, 2]]);
        $this->assertSame(1, substr_count($cancelOutput, 'RESULT:CANCELLED'));
        $this->assertSame(
            EmployeeInvitation::STATUS_CANCELLED,
            $secondInvitation->fresh()->status,
        );
        $this->assertSame(0, DB::table('employee_invitation_outbox')
            ->where('invitation_id', $secondInvitation->getKey())
            ->whereIn('status', [
                EmployeeInvitationOutbox::STATUS_PENDING,
                EmployeeInvitationOutbox::STATUS_QUEUED,
                EmployeeInvitationOutbox::STATUS_PROCESSING,
            ])
            ->count());
    }

    public function test_mysql_parallel_resends_cannot_exceed_rolling_window_limit(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->ageLatestDeliveryIntent($invitation);
            app(EmployeeInvitationService::class)->resend(
                $tenant,
                (string) $invitation->getKey(),
                $owner,
            );
        }

        $this->ageLatestDeliveryIntent($invitation);
        $worker = [
            'action' => 'resend',
            'tenant_id' => (string) $tenant->getKey(),
            'employee_id' => (string) $employee->getKey(),
            'invitation_id' => (string) $invitation->getKey(),
            'actor_id' => (string) $owner->getKey(),
        ];
        $processes = $this->runConcurrentInvitationWorkers(
            [$worker, $worker],
            [(string) $employee->getKey()],
        );
        $output = $processes[0]->getOutput().$processes[1]->getOutput();

        $this->assertSame([2, 2], [$processes[0]->getExitCode(), $processes[1]->getExitCode()]);
        $this->assertSame(2, substr_count($output, 'RESULT:INVITATION_RESEND_LIMIT'));
        $this->assertSame(4, $invitation->fresh()->token_version);
        $this->assertSame(4, DB::table('employee_invitation_events')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('event_type', 'delivery_intent')
            ->count());
    }

    public function test_mysql_acceptance_rolls_back_partial_link_and_revocation_retains_history(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        $claimant = User::factory()->create([
            'email' => $employee->email,
            'email_verified_at' => now(),
        ]);
        $token = app(EmployeeInvitationCapability::class)->issue($invitation);
        $checkConstraint = 'employee_user_links_force_mysql_test_failure';

        DB::statement(
            "ALTER TABLE employee_user_links ADD CONSTRAINT `{$checkConstraint}` CHECK (1 = 0)",
        );

        try {
            app(EmployeeInvitationService::class)->accept(
                (string) $invitation->getKey(),
                $token,
                $claimant,
            );
            $this->fail('Acceptance should roll back when the account-link insert fails.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($checkConstraint, $exception->getMessage());
        } finally {
            DB::statement(
                "ALTER TABLE employee_user_links DROP CHECK `{$checkConstraint}`",
            );
        }

        $this->assertSame(EmployeeInvitation::STATUS_PENDING, $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->claimed_user_id);
        $this->assertSame(0, DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $claimant->getKey())
            ->count());
        $this->assertSame(0, DB::table('employee_user_links')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->count());
        $this->assertSame(0, DB::table('employee_invitation_events')
            ->where('invitation_id', $invitation->getKey())
            ->where('event_type', 'invitation_accepted')
            ->count());

        $activeEmployee = Employee::factory()->forTenant($tenant)->create();
        $activeInvitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $activeEmployee->getKey(),
            $owner,
        );
        $activeUser = User::factory()->create([
            'email' => $activeEmployee->email,
            'email_verified_at' => now(),
        ]);
        $accepted = app(EmployeeInvitationService::class)->accept(
            (string) $activeInvitation->getKey(),
            app(EmployeeInvitationCapability::class)->issue($activeInvitation),
            $activeUser,
        );
        $link = DB::table('employee_user_links')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $activeEmployee->getKey())
            ->first();

        app(EmployeeUserLinkService::class)->revoke(
            $tenant,
            (string) $link->id,
            $owner,
            'MySQL integration revoke',
        );

        $this->assertSame(EmployeeInvitation::STATUS_ACCEPTED, $accepted->fresh()->status);
        $this->assertSame(1, DB::table('employee_user_links')
            ->where('id', $link->id)
            ->whereNotNull('revoked_at')
            ->whereNotNull('effective_to')
            ->count());
        $this->assertSame(1, DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $activeUser->getKey())
            ->where('status', 'revoked')
            ->count());
        $this->assertSame(1, DB::table('employee_invitation_events')
            ->where('invitation_id', $activeInvitation->getKey())
            ->where('event_type', 'invitation_accepted')
            ->count());
        $this->assertSame(1, DB::table('employee_invitation_events')
            ->where('employee_id', $activeEmployee->getKey())
            ->where('event_type', 'account_link_revoked')
            ->count());
    }

    public function test_mysql_parallel_outbox_dispatch_and_worker_delivery_are_single_effect(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        $outbox = $invitation->outbox()->firstOrFail();
        $dispatchWorker = [
            'action' => 'dispatch',
            'tenant_id' => (string) $tenant->getKey(),
            'actor_id' => (string) $owner->getKey(),
        ];

        $dispatchProcesses = $this->runConcurrentInvitationWorkers(
            [$dispatchWorker, $dispatchWorker],
            [],
            [(string) $outbox->getKey()],
        );
        $dispatchOutput = $dispatchProcesses[0]->getOutput().$dispatchProcesses[1]->getOutput();

        $this->assertSame([0, 0], [
            $dispatchProcesses[0]->getExitCode(),
            $dispatchProcesses[1]->getExitCode(),
        ]);
        $this->assertSame(1, substr_count($dispatchOutput, 'RESULT:DISPATCHED:1:0'));
        $this->assertSame(1, substr_count($dispatchOutput, 'RESULT:DISPATCHED:0:0'));

        $outbox->refresh();
        $this->assertSame(EmployeeInvitationOutbox::STATUS_QUEUED, $outbox->status);
        $this->assertSame(1, $outbox->dispatch_attempts);
        $this->assertNotNull($outbox->queue_job_id);
        $this->assertSame(1, DB::table('jobs')
            ->where('id', $outbox->queue_job_id)
            ->where('queue', 'email-outbox')
            ->count());

        $deliveryWorker = [
            'action' => 'deliver',
            'tenant_id' => (string) $tenant->getKey(),
            'actor_id' => (string) $owner->getKey(),
            'employee_id' => (string) $employee->getKey(),
            'invitation_id' => (string) $invitation->getKey(),
            'outbox_id' => (string) $outbox->getKey(),
        ];
        $deliveryProcesses = $this->runConcurrentInvitationWorkers(
            [$deliveryWorker, $deliveryWorker],
            [],
            [(string) $outbox->getKey()],
        );

        $this->assertSame([0, 0], [
            $deliveryProcesses[0]->getExitCode(),
            $deliveryProcesses[1]->getExitCode(),
        ]);
        $this->assertSame(EmployeeInvitationOutbox::STATUS_PROCESSED, $outbox->fresh()->status);
        $this->assertSame(1, $outbox->fresh()->attempts);
        $this->assertNotNull($outbox->fresh()->processed_at);
    }

    public function test_mysql_worker_suppresses_rotated_and_cancelled_outbox_deliveries(): void
    {
        Notification::fake();
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $invitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $employee->getKey(),
            $owner,
        );
        $staleOutbox = $invitation->outbox()->firstOrFail();
        $this->ageLatestDeliveryIntent($invitation);
        app(EmployeeInvitationService::class)->resend(
            $tenant,
            (string) $invitation->getKey(),
            $owner,
        );

        app(EmployeeInvitationOutboxDeliveryService::class)->deliver((string) $staleOutbox->getKey());
        $this->assertSame(EmployeeInvitationOutbox::STATUS_CANCELLED, $staleOutbox->fresh()->status);
        Notification::assertNothingSent();

        $currentOutbox = $invitation->outbox()
            ->where('delivery_version', 2)
            ->firstOrFail();
        app(EmployeeInvitationOutboxDeliveryService::class)->deliver((string) $currentOutbox->getKey());
        $this->assertSame(EmployeeInvitationOutbox::STATUS_PROCESSED, $currentOutbox->fresh()->status);
        Notification::assertSentOnDemand(EmployeeInvitationNotification::class);

        Notification::fake();
        $cancelledEmployee = Employee::factory()->forTenant($tenant)->create();
        $cancelledInvitation = app(EmployeeInvitationService::class)->create(
            $tenant,
            (string) $cancelledEmployee->getKey(),
            $owner,
        );
        app(EmployeeInvitationService::class)->cancel(
            $tenant,
            (string) $cancelledInvitation->getKey(),
            $owner,
        );
        $cancelledOutbox = $cancelledInvitation->outbox()->firstOrFail();
        app(EmployeeInvitationOutboxDeliveryService::class)->deliver((string) $cancelledOutbox->getKey());

        $this->assertSame(EmployeeInvitationOutbox::STATUS_CANCELLED, $cancelledOutbox->fresh()->status);
        $this->assertSame(0, $cancelledOutbox->fresh()->attempts);
        Notification::assertNothingSent();
    }

    /**
     * @return array{Tenant, User}
     */
    private function createTenantOwner(?Tenant $tenant = null): array
    {
        $tenant ??= Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant->getKey(), ['role' => 'owner']);

        return [$tenant, $owner];
    }

    private function createMember(Tenant $tenant, string $role): User
    {
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->getKey(), ['role' => $role]);

        return $user;
    }

    private function createActiveLink(Tenant $tenant, Employee $employee, User $user, User $creator): void
    {
        DB::table('employee_user_links')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'user_id' => $user->getKey(),
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
            'revoked_at' => null,
            'created_by_user_id' => $creator->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createInvitationRow(
        string $id,
        Tenant $tenant,
        Employee $employee,
        User $owner,
    ): void {
        DB::table('employee_invitations')->insert([
            'id' => $id,
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'invited_by_user_id' => $owner->getKey(),
            'recipient_email_hmac' => str_repeat('a', 64),
            'digest_key_version' => 1,
            'signing_key_version' => 1,
            'status' => 'pending',
            'token_version' => 1,
            'expires_at' => now()->addHours(72),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertConstraintViolation(callable $operation, string $constraint): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertStringContainsString($constraint, $exception->getMessage());

            return;
        }

        $this->fail("Expected MySQL to reject the operation using {$constraint}.");
    }

    /**
     * @param  array{expires: int, token_version: int, signing_key_version: int, signature: string}  $token
     * @return list<Process>
     */
    private function concurrentInvitationProcesses(
        Tenant $tenant,
        Employee $employee,
        EmployeeInvitation $invitation,
        User $actor,
        string $action,
        array $token = [],
    ): array {
        $worker = [
            'action' => $action,
            'tenant_id' => (string) $tenant->getKey(),
            'employee_id' => (string) $employee->getKey(),
            'invitation_id' => (string) $invitation->getKey(),
            'actor_id' => (string) $actor->getKey(),
            'token' => $token,
        ];

        return $this->runConcurrentInvitationWorkers(
            [$worker, $worker],
            [(string) $employee->getKey()],
        );
    }

    /**
     * @param  list<array{
     *     action: string,
     *     tenant_id: string,
     *     actor_id: string,
     *     employee_id?: string,
     *     invitation_id?: string,
     *     outbox_id?: string,
     *     token?: array{expires: int, token_version: int, signing_key_version: int, signature: string}
     * }>  $workers
     * @param  list<string>  $employeeIds
     * @param  list<string>  $outboxIds
     * @return list<Process>
     */
    private function runConcurrentInvitationWorkers(
        array $workers,
        array $employeeIds = [],
        array $outboxIds = [],
    ): array {
        $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$worker = json_decode(getenv('ORVANTA_TEST_WORKER'), true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
$service = app(App\Services\Authentication\EmployeeInvitationService::class);
try {
    switch ($worker['action']) {
        case 'accept':
            $actor = App\Models\User::query()->findOrFail((int) $worker['actor_id']);
            $service->accept($worker['invitation_id'], $worker['token'], $actor);
            fwrite(STDOUT, "RESULT:ACCEPTED\n");
            break;
        case 'resend':
            $tenant = App\Models\Tenant::query()->findOrFail($worker['tenant_id']);
            $actor = App\Models\User::query()->findOrFail((int) $worker['actor_id']);
            $service->resend($tenant, $worker['invitation_id'], $actor);
            fwrite(STDOUT, "RESULT:RESEND\n");
            break;
        case 'cancel':
            $tenant = App\Models\Tenant::query()->findOrFail($worker['tenant_id']);
            $actor = App\Models\User::query()->findOrFail((int) $worker['actor_id']);
            $service->cancel($tenant, $worker['invitation_id'], $actor);
            fwrite(STDOUT, "RESULT:CANCELLED\n");
            break;
        case 'create':
            $tenant = App\Models\Tenant::query()->findOrFail($worker['tenant_id']);
            $actor = App\Models\User::query()->findOrFail((int) $worker['actor_id']);
            $service->create($tenant, $worker['employee_id'], $actor);
            fwrite(STDOUT, "RESULT:CREATED\n");
            break;
        case 'dispatch':
            $result = app(App\Services\Authentication\EmployeeInvitationOutboxDispatcher::class)->dispatch(1);
            fwrite(STDOUT, 'RESULT:DISPATCHED:'.$result['dispatched'].':'.$result['failed']."\n");
            break;
        case 'deliver':
            app(App\Services\Authentication\EmployeeInvitationOutboxDeliveryService::class)
                ->deliver($worker['outbox_id']);
            fwrite(STDOUT, "RESULT:DELIVERED\n");
            break;
        default:
            throw new RuntimeException('Unsupported concurrent invitation test action.');
    }
} catch (App\Services\Authentication\EmployeeInvitationException $exception) {
    fwrite(STDOUT, 'RESULT:'.$exception->errorCode."\n");
    exit(2);
}
PHP;
        $processes = [];

        foreach ($workers as $worker) {
            $environment = array_merge($this->workerEnvironment(), [
                'ORVANTA_TEST_WORKER' => json_encode($worker, JSON_THROW_ON_ERROR),
            ]);
            $processes[] = new Process([PHP_BINARY, '-r', $script], base_path(), $environment, timeout: 30);
        }

        DB::beginTransaction();

        try {
            if ($employeeIds !== []) {
                $lockedEmployeeIds = Employee::query()
                    ->whereIn('id', $employeeIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn (string $id): string => (string) $id)
                    ->all();

                $this->assertEqualsCanonicalizing(array_unique($employeeIds), $lockedEmployeeIds);
            }

            if ($outboxIds !== []) {
                $lockedOutboxIds = DB::table('employee_invitation_outbox')
                    ->whereIn('id', $outboxIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn (string $id): string => (string) $id)
                    ->all();

                $this->assertEqualsCanonicalizing(array_unique($outboxIds), $lockedOutboxIds);
            }

            foreach ($processes as $process) {
                $process->start();
            }

            $this->waitForConcurrentProcesses($processes);
            usleep(250000);
            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            throw $exception;
        }

        foreach ($processes as $process) {
            $process->wait();
        }

        return $processes;
    }

    /**
     * @param  list<Process>  $processes
     */
    private function waitForConcurrentProcesses(array $processes): void
    {
        $deadline = microtime(true) + 25;

        while (microtime(true) < $deadline) {
            $bothReady = true;

            foreach ($processes as $process) {
                if (str_contains($process->getOutput(), "READY\n")) {
                    continue;
                }

                if (! $process->isRunning()) {
                    $this->fail($process->getErrorOutput().$process->getOutput());
                }

                $bothReady = false;
            }

            if ($bothReady) {
                return;
            }

            usleep(10000);
        }

        $output = implode("\n", array_map(
            fn (Process $process): string => trim($process->getErrorOutput().$process->getOutput()),
            $processes,
        ));

        $this->fail('Concurrent MySQL workers did not reach the row-lock barrier in time. '.$output);
    }

    /**
     * @return array<string, string>
     */
    private function workerEnvironment(): array
    {
        $database = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) ($database['password'] ?? ''),
            'DB_URL' => '',
            'DB_QUEUE_TABLE' => 'jobs',
            'DB_QUEUE' => 'default',
            'DB_QUEUE_CONNECTION' => 'mysql',
            'QUEUE_CONNECTION' => 'database',
            'EMAIL_OUTBOX_QUEUE_CONNECTION' => 'email-outbox',
            'EMAIL_OUTBOX_QUEUE' => 'email-outbox',
            'EMPLOYEE_INVITATION_URL' => 'https://mobile.example.test/invitations',
            'EMPLOYEE_INVITATION_DIGEST_ACTIVE_KEY_VERSION' => '1',
            'EMPLOYEE_INVITATION_DIGEST_KEYS' => json_encode(
                [1 => 'mysql-invitation-digest-key-material-v1-32-bytes'],
                JSON_THROW_ON_ERROR,
            ),
            'EMPLOYEE_INVITATION_SIGNING_ACTIVE_KEY_VERSION' => '1',
            'EMPLOYEE_INVITATION_SIGNING_KEYS' => json_encode(
                [1 => 'mysql-invitation-signing-key-material-v1-32-bytes'],
                JSON_THROW_ON_ERROR,
            ),
            'EMAIL_OUTBOX_IDEMPOTENCY_ACTIVE_KEY_VERSION' => '1',
            'EMAIL_OUTBOX_IDEMPOTENCY_KEYS' => json_encode(
                [1 => 'mysql-email-outbox-idempotency-key-material-v1'],
                JSON_THROW_ON_ERROR,
            ),
            'MAIL_MAILER' => 'array',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ];
    }

    private function ageLatestDeliveryIntent(EmployeeInvitation $invitation): void
    {
        $eventId = DB::table('employee_invitation_events')
            ->where('invitation_id', $invitation->getKey())
            ->where('event_type', 'delivery_intent')
            ->orderByDesc('token_version')
            ->value('id');

        $this->assertNotNull($eventId);
        DB::table('employee_invitation_events')
            ->where('id', $eventId)
            ->update(['occurred_at' => now()->subSeconds(61)]);
    }

    private function runMigrationPath(
        string $command,
        string $path,
        int $expectedExitCode,
        array $options = [],
    ): string {
        try {
            $exitCode = Artisan::call($command, array_merge([
                '--path' => [$path],
                '--force' => true,
            ], $options));
            $output = Artisan::output();
        } catch (Throwable $exception) {
            $exitCode = 1;
            $output = $exception->getMessage();
        }

        $this->assertSame($expectedExitCode, $exitCode, $output);

        return $output;
    }

    private function assertMigrationPathRefused(string $command, string $path, string $reason): void
    {
        $batch = $this->isolateMigrationBatch($path);
        $output = $this->runMigrationPath($command, $path, 1, ['--batch' => $batch]);
        $this->assertStringContainsString($reason, $output);
        $this->assertDatabaseHas('migrations', [
            'migration' => pathinfo($path, PATHINFO_FILENAME),
        ]);
    }

    private function isolateMigrationBatch(string $path): int
    {
        $batch = (int) DB::table('migrations')->max('batch') + 1;
        $updated = DB::table('migrations')
            ->where('migration', pathinfo($path, PATHINFO_FILENAME))
            ->update(['batch' => $batch]);

        $this->assertSame(1, $updated, "Could not isolate migration batch for {$path}.");

        return $batch;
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
            'SELECT VERSION() AS server_version, DATABASE() AS selected_database, @@port AS server_port, CURRENT_USER() AS authenticated_as',
        );
        $this->assertSame($database['database'], $identity->selected_database);
        $this->assertSame(3307, (int) $identity->server_port);
        $this->assertStringStartsWith('8.4.', (string) $identity->server_version);
        $this->assertSame((string) $database['username'].'@127.0.0.1', $identity->authenticated_as);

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
}
