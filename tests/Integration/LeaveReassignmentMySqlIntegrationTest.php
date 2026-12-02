<?php

namespace Tests\Integration;

use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\LeaveApprovalWorkflowStep;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestApprovalStep;
use App\Models\LeaveRequestEvent;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Leave\LeaveRequestService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class LeaveReassignmentMySqlIntegrationTest extends TestCase
{
    public function test_leave_migration_rolls_back_and_reapplies_on_empty_disposable_schema(): void
    {
        $tables = [
            'leave_configuration_events',
            'leave_request_events',
            'leave_request_approval_steps',
            'leave_requests',
            'leave_approval_workflow_steps',
            'leave_types',
        ];
        foreach ($tables as $table) {
            $this->assertFalse(DB::table($table)->exists(), "Refusing to roll back non-empty {$table}.");
        }

        foreach (['leave_balance_events', 'leave_balance_reservations', 'leave_balances'] as $table) {
            $this->assertFalse(DB::table($table)->exists(), "Refusing to roll back non-empty {$table}.");
        }
        $balancePath = 'database/migrations/2026_11_14_070325_create_leave_balance_tables.php';
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $balancePath, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('leave_balances'));
        $path = 'database/migrations/2026_11_14_011035_create_leave_management_tables.php';
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]), Artisan::output());
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]), Artisan::output());
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $balancePath, '--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('leave_balances'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORVANTA_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Disposable MySQL integration is not enabled.');
        }

        $database = config('database.connections.mysql');
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', $database['host']);
        $this->assertSame('3307', (string) $database['port']);
        $this->assertStringStartsWith('orvanta_phase41_it_', (string) $database['database']);
        $this->assertStringStartsWith('orv41_', (string) $database['username']);
        $this->assertSame('', (string) ($database['url'] ?? ''));
        $guard = getenv('ORVANTA_MYSQL_TEST_GUARD');
        $this->assertIsString($guard);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $guard);
        $server = DB::selectOne(
            'SELECT VERSION() AS version, DATABASE() AS db, @@port AS port, @@datadir AS datadir, CURRENT_USER() AS user, @@transaction_isolation AS isolation_level',
        );
        $this->assertStringStartsWith('8.4.', $server->version);
        $this->assertSame($database['database'], $server->db);
        $this->assertSame(3307, (int) $server->port);
        $this->assertStringContainsString('orvanta-phase-41-', strtolower($server->datadir));
        $this->assertSame($database['username'].'@127.0.0.1', $server->user);
        $this->assertSame('REPEATABLE-READ', $server->isolation_level);
        $this->assertSame($guard, DB::table('orvanta_mysql_test_guard')->value('guard_value'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
    }

    public function test_parallel_reassignments_produce_one_success_and_one_conflict(): void
    {
        $tenant = Tenant::factory()->create();
        $owners = collect(range(1, 5))->map(function () use ($tenant): User {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $user->tenants()->attach($tenant->id, ['role' => 'owner']);

            return $user;
        });
        [$original, $replacementA, $replacementB, $actorA, $actorB] = $owners->all();
        $employeeUser = User::factory()->create(['email_verified_at' => now()]);
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);
        $employee = Employee::factory()->forTenant($tenant)->create();
        $type = LeaveType::factory()->forTenant($tenant)->create();
        $snapshot = ['steps' => [['step_order' => 1, 'approver_user_id' => $original->id]]];
        $request = LeaveRequest::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'requested_by_user_id' => $employeeUser->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-02',
            'reason' => 'Concurrency test',
            'status' => 'pending',
            'workflow_snapshot' => $snapshot,
            'submitted_at' => now(),
        ]);
        LeaveRequestApprovalStep::query()->create([
            'tenant_id' => $tenant->id,
            'leave_request_id' => $request->id,
            'step_order' => 1,
            'approver_user_id' => $original->id,
            'status' => 'pending',
        ]);

        $workers = [];
        foreach ([[$actorA, $replacementA], [$actorB, $replacementB]] as [$actor, $replacement]) {
            $workers[] = $this->worker([
                'token' => $actor->createToken('reassignment-test')->plainTextToken,
                'tenant_id' => $tenant->id,
                'request_id' => $request->id,
                'expected_approver_user_id' => $original->id,
                'approver_user_id' => $replacement->id,
            ]);
        }

        $results = $this->raceOnRequest($request, $workers);
        $this->assertEqualsCanonicalizing([200, 409], array_column($results, 'status'));
        $conflict = collect($results)->firstWhere('status', 409);
        $this->assertSame('APPROVER_CHANGED', $conflict['code']);
        $step = LeaveRequestApprovalStep::query()->where('leave_request_id', $request->id)->sole();
        $this->assertContains((int) $step->approver_user_id, [$replacementA->id, $replacementB->id]);
        $this->assertSame('pending', $step->status);
        $this->assertSame('pending', $request->fresh()->status);
        $this->assertEquals($snapshot, $request->fresh()->workflow_snapshot);
        $event = LeaveRequestEvent::query()->where('leave_request_id', $request->id)
            ->where('event_type', 'approver_reassigned')->sole();
        $this->assertSame((int) $step->approver_user_id, (int) $event->payload['new_approver_user_id']);
        $this->assertSame((int) $original->id, (int) $event->payload['previous_approver_user_id']);
        $this->assertSame(1, $event->payload['step_order']);
        $this->assertContains((int) $event->actor_user_id, [$actorA->id, $actorB->id]);
    }

    public function test_parallel_leave_requests_cannot_overdraw_balance(): void
    {
        $fixture = $this->fixture();
        $fixture['request']->leaveType->update(['tracks_balance' => true]);
        LeaveApprovalWorkflowStep::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'step_order' => 1, 'approver_user_id' => $fixture['original']->id,
        ]);
        $balance = LeaveBalance::query()->create([
            'tenant_id' => $fixture['tenant']->id, 'employee_id' => $fixture['request']->employee_id,
            'leave_type_id' => $fixture['request']->leave_type_id, 'year' => 2026,
            'allocated_days' => 1, 'reserved_days' => 0, 'used_days' => 0,
        ]);
        $token = $fixture['employeeUser']->createToken('balance-concurrency')->plainTextToken;
        $workers = [];
        foreach (['2026-12-10', '2026-12-12'] as $date) {
            $workers[] = $this->worker([
                'token' => $token, 'tenant_id' => $fixture['tenant']->id, 'path' => '/api/v1/leave/me/requests',
                'body' => ['leave_type_id' => $fixture['request']->leave_type_id, 'start_date' => $date, 'end_date' => $date, 'reason' => 'Concurrent leave'],
            ]);
        }

        DB::beginTransaction();
        try {
            User::query()->whereKey($fixture['employeeUser']->id)->lockForUpdate()->firstOrFail();
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 60;
            $blocked = [];
            $connections = [];
            do {
                $processes = collect(DB::select('SHOW FULL PROCESSLIST'))->keyBy('Id');
                foreach ($workers as $index => $worker) {
                    $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
                    if (preg_match('/CONNECTION:(\d+)/', $worker->getOutput(), $match)) {
                        $connections[$index] = (int) $match[1];
                        $process = $processes->get((int) $match[1]);
                        if ($process !== null && str_contains(strtolower((string) $process->Info), 'users')
                            && str_contains(strtolower((string) $process->Info), 'for update')) {
                            $blocked[$index] = true;
                        }
                    }
                }
                if (count($blocked) === count($workers)) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            $this->assertCount(2, $blocked, 'Both workers must reach the locked employee user.');
            $this->assertCount(2, array_unique($connections));
            DB::commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }
        $results = array_map(function (Process $worker): array {
            $line = collect(explode("\n", trim($worker->getOutput())))->first(fn (string $line): bool => str_starts_with($line, 'RESULT:'));
            $this->assertIsString($line);

            return json_decode(substr($line, 7), true, flags: JSON_THROW_ON_ERROR);
        }, $workers);
        $this->assertEqualsCanonicalizing([201, 409], array_column($results, 'status'));
        $this->assertSame('INSUFFICIENT_LEAVE_BALANCE', collect($results)->firstWhere('status', 409)['code']);
        $this->assertSame(1, $balance->fresh()->reserved_days);
        $this->assertSame(0, $balance->fresh()->used_days);
        $this->assertSame(1, DB::table('leave_balance_reservations')->where('leave_balance_id', $balance->id)->count());
    }

    public function test_reassignment_racing_approval_preserves_authorized_state(): void
    {
        $fixture = $this->fixture();
        $reassign = $this->reassignmentWorker($fixture, $fixture['actor'], $fixture['replacement']);
        $approve = $this->httpWorker($fixture, $fixture['original'], 'decision', ['decision' => 'approve']);
        [$reassignment, $decision] = $this->raceOnRequest($fixture['request'], [$reassign, $approve]);

        $this->assertSame(200, $reassignment['status'] === 200 ? $reassignment['status'] : $decision['status']);
        $step = $fixture['request']->approvalSteps()->sole();
        if ($reassignment['status'] === 200) {
            $this->assertSame(403, $decision['status']);
            $this->assertSame('pending', $fixture['request']->fresh()->status);
            $this->assertSame('pending', $step->status);
            $this->assertSame($fixture['replacement']->id, $step->approver_user_id);
            $this->assertSame(1, $fixture['request']->events()->where('event_type', 'approver_reassigned')->count());
            $this->assertSame(0, $fixture['request']->events()->where('event_type', 'approved_step')->count());
        } else {
            $this->assertSame(409, $reassignment['status']);
            $this->assertSame(200, $decision['status']);
            $this->assertSame('approved', $fixture['request']->fresh()->status);
            $this->assertSame('approved', $step->status);
            $this->assertSame($fixture['original']->id, $step->approver_user_id);
            $this->assertSame(0, $fixture['request']->events()->where('event_type', 'approver_reassigned')->count());
            $this->assertSame(1, $fixture['request']->events()->where('event_type', 'approved_step')->count());
        }
        $this->assertEquals($fixture['snapshot'], $fixture['request']->fresh()->workflow_snapshot);
    }

    public function test_reassignment_racing_cancellation_remains_consistent(): void
    {
        $fixture = $this->fixture();
        $reassign = $this->reassignmentWorker($fixture, $fixture['actor'], $fixture['replacement']);
        $cancel = $this->httpWorker($fixture, $fixture['employeeUser'], 'cancel', []);
        [$reassignment, $cancellation] = $this->raceOnRequest($fixture['request'], [$reassign, $cancel]);

        $this->assertSame(200, $cancellation['status']);
        $this->assertContains($reassignment['status'], [200, 409]);
        $this->assertSame('cancelled', $fixture['request']->fresh()->status);
        $step = $fixture['request']->approvalSteps()->sole();
        $this->assertSame('cancelled', $step->status);
        $this->assertSame(
            $reassignment['status'] === 200 ? $fixture['replacement']->id : $fixture['original']->id,
            $step->approver_user_id,
        );
        $this->assertSame($reassignment['status'] === 200 ? 1 : 0, $fixture['request']->events()->where('event_type', 'approver_reassigned')->count());
        $this->assertSame(1, $fixture['request']->events()->where('event_type', 'cancelled')->count());
        $this->assertEquals($fixture['snapshot'], $fixture['request']->fresh()->workflow_snapshot);
    }

    public function test_reassignment_rolls_back_when_audit_insert_fails(): void
    {
        $fixture = $this->fixture();
        DB::unprepared("CREATE TRIGGER orvanta_test_reassignment_failure BEFORE INSERT ON leave_request_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced audit failure'");
        try {
            try {
                app(LeaveRequestService::class)->reassignApprover(
                    $fixture['actor'], $fixture['tenant'], $fixture['request']->id, 1,
                    $fixture['original']->id, $fixture['replacement']->id,
                );
                $this->fail('The audit failure must abort reassignment.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('forced audit failure', $exception->getMessage());
            }
        } finally {
            DB::unprepared('DROP TRIGGER orvanta_test_reassignment_failure');
        }

        $this->assertSame($fixture['original']->id, $fixture['request']->approvalSteps()->sole()->approver_user_id);
        $this->assertSame('pending', $fixture['request']->fresh()->status);
        $this->assertSame(0, $fixture['request']->events()->where('event_type', 'approver_reassigned')->count());
        $this->assertEquals($fixture['snapshot'], $fixture['request']->fresh()->workflow_snapshot);
    }

    public function test_multiple_reassignments_stale_retries_and_foreign_tenant_are_isolated(): void
    {
        $fixture = $this->fixture();
        $service = app(LeaveRequestService::class);
        $service->reassignApprover($fixture['actor'], $fixture['tenant'], $fixture['request']->id, 1, $fixture['original']->id, $fixture['replacement']->id);
        $stale = $this->reassignmentWorker($fixture, $fixture['actor'], $fixture['replacement']);
        $stale->run();
        $this->assertTrue($stale->isSuccessful(), $stale->getErrorOutput());
        $this->assertStringContainsString('"status":409', $stale->getOutput());
        $this->assertStringContainsString('"code":"APPROVER_CHANGED"', $stale->getOutput());
        $service->reassignApprover($fixture['actor'], $fixture['tenant'], $fixture['request']->id, 1, $fixture['replacement']->id, $fixture['other']->id);

        $foreign = $this->fixture();
        $foreignAttempt = $this->httpWorker($fixture, $foreign['actor'], 'reassignment', [
            'expected_approver_user_id' => $fixture['other']->id,
            'approver_user_id' => $foreign['replacement']->id,
        ], $foreign['tenant']);
        $foreignAttempt->run();
        $this->assertTrue($foreignAttempt->isSuccessful(), $foreignAttempt->getErrorOutput());
        $this->assertStringContainsString('"status":404', $foreignAttempt->getOutput());

        $events = $fixture['request']->events()->where('event_type', 'approver_reassigned')->get();
        $this->assertCount(2, $events);
        $this->assertEqualsCanonicalizing([
            [$fixture['original']->id, $fixture['replacement']->id],
            [$fixture['replacement']->id, $fixture['other']->id],
        ], $events->map(fn (LeaveRequestEvent $event): array => [
            $event->payload['previous_approver_user_id'], $event->payload['new_approver_user_id'],
        ])->all());
        $this->assertSame($fixture['other']->id, $fixture['request']->approvalSteps()->sole()->approver_user_id);
        $this->assertEquals($fixture['snapshot'], $fixture['request']->fresh()->workflow_snapshot);
        $this->assertSame(0, $foreign['request']->events()->count());
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $owners = collect(range(1, 4))->map(function () use ($tenant): User {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $user->tenants()->attach($tenant->id, ['role' => 'owner']);

            return $user;
        });
        [$original, $replacement, $actor, $other] = $owners->all();
        $employeeUser = User::factory()->create(['email_verified_at' => now()]);
        $employeeUser->tenants()->attach($tenant->id, ['role' => 'employee']);
        $employee = Employee::factory()->forTenant($tenant)->create();
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'user_id' => $employeeUser->id,
            'effective_from' => '2026-01-01', 'created_by_user_id' => $actor->id,
        ]);
        $type = LeaveType::factory()->forTenant($tenant)->create();
        $snapshot = ['steps' => [['step_order' => 1, 'approver_user_id' => $original->id]]];
        $request = LeaveRequest::query()->create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'requested_by_user_id' => $employeeUser->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-02',
            'reason' => 'Concurrency test', 'status' => 'pending', 'workflow_snapshot' => $snapshot, 'submitted_at' => now(),
        ]);
        LeaveRequestApprovalStep::query()->create([
            'tenant_id' => $tenant->id, 'leave_request_id' => $request->id, 'step_order' => 1,
            'approver_user_id' => $original->id, 'status' => 'pending',
        ]);

        return compact('tenant', 'original', 'replacement', 'actor', 'other', 'employeeUser', 'request', 'snapshot');
    }

    /** @param array<string, mixed> $fixture */
    private function reassignmentWorker(array $fixture, User $actor, User $replacement): Process
    {
        return $this->httpWorker($fixture, $actor, 'reassignment', [
            'expected_approver_user_id' => $fixture['original']->id, 'approver_user_id' => $replacement->id,
        ]);
    }

    /** @param array<string, mixed> $fixture
     * @param  array<string, mixed>  $body
     */
    private function httpWorker(array $fixture, User $actor, string $action, array $body, ?Tenant $tenant = null): Process
    {
        $id = $fixture['request']->id;
        $path = match ($action) {
            'reassignment' => "/api/v1/leave/requests/{$id}/steps/1/reassignment",
            'decision' => "/api/v1/leave/requests/{$id}/decision",
            'cancel' => "/api/v1/leave/me/requests/{$id}/cancel",
        };

        return $this->worker([
            'token' => $actor->createToken('reassignment-test')->plainTextToken,
            'tenant_id' => ($tenant ?? $fixture['tenant'])->id, 'path' => $path, 'body' => $body,
        ]);
    }

    /** @param list<Process> $workers
     * @return list<array<string, mixed>>
     */
    private function raceOnRequest(LeaveRequest $request, array $workers): array
    {
        DB::beginTransaction();
        try {
            LeaveRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 60;
            $blocked = [];
            $connectionIds = [];
            do {
                $processes = collect(DB::select('SHOW FULL PROCESSLIST'))->keyBy('Id');
                foreach ($workers as $index => $worker) {
                    $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
                    if (preg_match('/CONNECTION:(\d+)/', $worker->getOutput(), $match)) {
                        $connectionIds[$index] = (int) $match[1];
                        $process = $processes->get((int) $match[1]);
                        if ($process !== null && str_contains(strtolower((string) $process->Info), 'leave_requests')
                            && str_contains(strtolower((string) $process->Info), 'for update')) {
                            $blocked[$index] = true;
                        }
                    }
                }
                if (count($blocked) === count($workers)) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            $this->assertCount(count($workers), $blocked, 'Workers did not reach the locked request on separate MySQL connections.');
            $this->assertCount(count($workers), array_unique($connectionIds), 'Workers must use separate MySQL connections.');
            DB::commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }

        return array_map(function (Process $worker): array {
            $line = collect(explode("\n", trim($worker->getOutput())))
                ->first(fn (string $line): bool => str_starts_with($line, 'RESULT:'));
            $this->assertIsString($line);

            return json_decode(substr($line, 7), true, flags: JSON_THROW_ON_ERROR);
        }, $workers);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function worker(array $data): Process
    {
        $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$data = json_decode(getenv('ORVANTA_LEAVE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$path = $data['path'] ?? '/api/v1/leave/requests/'.$data['request_id'].'/steps/1/reassignment';
$body = $data['body'] ?? ['expected_approver_user_id' => $data['expected_approver_user_id'], 'approver_user_id' => $data['approver_user_id']];
$request = Illuminate\Http\Request::create(
    $path,
    'POST',
    [],
    [],
    [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$data['token'], 'HTTP_X_TENANT_ID' => $data['tenant_id'], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
    json_encode($body, JSON_THROW_ON_ERROR),
);
fwrite(STDOUT, "CONNECTION:".Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n");
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
$body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, 'RESULT:'.json_encode(['status' => $response->getStatusCode(), 'code' => $body['code'] ?? null], JSON_THROW_ON_ERROR)."\n");
PHP;
        $db = config('database.connections.mysql');

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'],
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
            'ORVANTA_LEAVE_WORKER' => json_encode($data, JSON_THROW_ON_ERROR),
        ], timeout: 90);
    }
}
