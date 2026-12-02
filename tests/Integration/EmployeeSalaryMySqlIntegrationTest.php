<?php

namespace Tests\Integration;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EmployeeSalaryMySqlIntegrationTest extends TestCase
{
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
        $server = DB::selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@port AS port, @@datadir AS datadir, CURRENT_USER() AS user, @@transaction_isolation AS isolation_level');
        $this->assertStringStartsWith('8.4.3', $server->version);
        $this->assertSame($database['database'], $server->db);
        $this->assertSame(3307, (int) $server->port);
        $this->assertStringContainsString('orvanta-phase-41-', strtolower($server->datadir));
        $this->assertSame($database['username'].'@127.0.0.1', $server->user);
        $this->assertSame('REPEATABLE-READ', $server->isolation_level);
        $this->assertSame($guard, DB::table('orvanta_mysql_test_guard')->value('guard_value'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
    }

    public function test_empty_salary_migration_rolls_back_and_reapplies(): void
    {
        $this->assertFalse(DB::table('employee_salaries')->exists());
        $path = 'database/migrations/2026_11_14_144829_create_employee_salaries_table.php';
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('employee_salaries'));
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $path, '--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('employee_salaries'));
    }

    public function test_decimal_amounts_remain_exact_through_api_and_mysql(): void
    {
        $fixture = $this->fixture();
        $url = '/api/v1/payroll/employees/'.$fixture['employee']->id.'/salary-history';
        foreach (['0.01', '9999999999999999.99'] as $amount) {
            $this->actingAs($fixture['first'])->withHeader('X-Tenant-ID', $fixture['tenant']->id)
                ->postJson($url, ['effective_date' => '2025-01-01', 'monthly_amount' => $amount])
                ->assertCreated()->assertJsonPath('data.monthly_amount', $amount);
        }
        $this->actingAs($fixture['first'])->withHeader('X-Tenant-ID', $fixture['tenant']->id)
            ->getJson($url)->assertOk()->assertJsonPath('data.0.monthly_amount', '9999999999999999.99')
            ->assertJsonPath('data.1.monthly_amount', '0.01');
        $this->assertSame(['0.01', '9999999999999999.99'], DB::table('employee_salaries')
            ->where('employee_id', $fixture['employee']->id)->orderBy('revision')->pluck('monthly_amount')->all());
    }

    public function test_parallel_revisions_use_separate_connections_and_preserve_both_audits(): void
    {
        $fixture = $this->fixture();
        $workers = [
            $this->worker($fixture, $fixture['first'], '111.11'),
            $this->worker($fixture, $fixture['second'], '222.22'),
        ];
        DB::beginTransaction();
        try {
            Employee::query()->whereKey($fixture['employee']->id)->lockForUpdate()->firstOrFail();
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
                        if ($process !== null && str_contains(strtolower((string) $process->Info), 'employees')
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
            $this->assertCount(2, $blocked, 'Both requests must wait on the employee lock.');
            $this->assertCount(2, array_unique($connectionIds), 'Workers must use separate MySQL connections.');
            DB::commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $result = collect(explode("\n", trim($worker->getOutput())))
                    ->first(fn (string $line): bool => str_starts_with($line, 'RESULT:'));
                $this->assertIsString($result);
                $this->assertSame(201, json_decode(substr($result, 7), true, flags: JSON_THROW_ON_ERROR)['status']);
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

        $rows = EmployeeSalary::query()->where('employee_id', $fixture['employee']->id)->orderBy('revision')->get();
        $this->assertSame([1, 2], $rows->pluck('revision')->all());
        $this->assertEqualsCanonicalizing(['111.11', '222.22'], $rows->pluck('monthly_amount')->all());
        $events = DB::table('employee_change_events')->where('employee_id', $fixture['employee']->id)->where('event_type', 'salary_recorded')->get();
        $this->assertCount(2, $events);
        foreach ($rows as $row) {
            $event = $events->first(fn ($item): bool => json_decode($item->context, true, flags: JSON_THROW_ON_ERROR)['salary_id'] === $row->id);
            $this->assertNotNull($event);
            $this->assertSame($row->created_by_user_id, $event->actor_user_id);
            $this->assertSame($row->revision, json_decode($event->context, true, flags: JSON_THROW_ON_ERROR)['revision']);
        }
    }

    public function test_audit_failure_rolls_back_salary_on_mysql(): void
    {
        $fixture = $this->fixture();
        DB::unprepared("CREATE TRIGGER reject_salary_event BEFORE INSERT ON employee_change_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit failure'");
        try {
            $this->actingAs($fixture['first'])->withHeader('X-Tenant-ID', $fixture['tenant']->id)
                ->postJson('/api/v1/payroll/employees/'.$fixture['employee']->id.'/salary-history', [
                    'effective_date' => '2026-01-01', 'monthly_amount' => '500.00',
                ])->assertStatus(500);
            $this->assertFalse(DB::table('employee_salaries')->where('employee_id', $fixture['employee']->id)->exists());
            $this->assertFalse(DB::table('employee_change_events')->where('employee_id', $fixture['employee']->id)->exists());
        } finally {
            DB::unprepared('DROP TRIGGER reject_salary_event');
        }
    }

    public function test_mysql_rejects_cross_tenant_salary_foreign_keys(): void
    {
        $first = $this->fixture();
        $second = $this->fixture();
        try {
            EmployeeSalary::factory()->create([
                'tenant_id' => $first['tenant']->id, 'employee_id' => $second['employee']->id,
                'created_by_user_id' => $first['first']->id,
            ]);
            $this->fail('Cross-tenant employee must be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsStringIgnoringCase('foreign key', $exception->getMessage());
        }
    }

    /** @return array{tenant: Tenant, first: User, second: User, employee: Employee} */
    private function fixture(): array
    {
        $tenant = Tenant::factory()->create();
        $first = User::factory()->create(['email_verified_at' => now()]);
        $second = User::factory()->create(['email_verified_at' => now()]);
        $first->tenants()->attach($tenant->id, ['role' => 'owner']);
        $second->tenants()->attach($tenant->id, ['role' => 'owner']);

        return ['tenant' => $tenant, 'first' => $first, 'second' => $second, 'employee' => Employee::factory()->forTenant($tenant)->create()];
    }

    /** @param array{tenant: Tenant, employee: Employee} $fixture */
    private function worker(array $fixture, User $actor, string $amount): Process
    {
        $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$data = json_decode(getenv('ORVANTA_SALARY_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$request = Illuminate\Http\Request::create(
    '/api/v1/payroll/employees/'.$data['employee_id'].'/salary-history', 'POST', [], [], [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$data['token'], 'HTTP_X_TENANT_ID' => $data['tenant_id'], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
    json_encode(['effective_date' => '2026-01-01', 'monthly_amount' => $data['amount']], JSON_THROW_ON_ERROR),
);
fwrite(STDOUT, "CONNECTION:".Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n");
fflush(STDOUT);
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
fwrite(STDOUT, 'RESULT:'.json_encode(['status' => $response->getStatusCode()], JSON_THROW_ON_ERROR)."\n");
PHP;
        $db = config('database.connections.mysql');

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'],
            'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
            'ORVANTA_SALARY_WORKER' => json_encode([
                'token' => $actor->createToken('salary-integration')->plainTextToken,
                'tenant_id' => $fixture['tenant']->id, 'employee_id' => $fixture['employee']->id, 'amount' => $amount,
            ], JSON_THROW_ON_ERROR),
        ], timeout: 90);
    }
}
