<?php

namespace Tests\Integration;

use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class AttendanceSchedulingMySqlIntegrationTest extends TestCase
{
    private const TEST_DATABASE_PREFIX = 'orvanta_phase14d_it_';

    private const MIGRATION = 'database/migrations/2026_11_12_123431_create_attendance_schedule_tables.php';

    private const ATTENDANCE_MIGRATION = 'database/migrations/2026_11_12_162114_create_attendance_engine_tables.php';

    private const CLEANUP_MIGRATION = 'database/migrations/2026_11_12_215313_create_attendance_photo_cleanup_intents_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORVANTA_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ORVANTA_MYSQL_INTEGRATION=1 to enable disposable MySQL integration tests.');
        }

        $this->assertIsolatedMySqlTarget();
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

    public function test_mysql_scheduling_migration_supports_constraints_rollback_and_reapply(): void
    {
        $this->assertSame('8.4.', substr((string) DB::selectOne('SELECT VERSION() AS version')->version, 0, 4));
        $this->assertSame('REPEATABLE-READ', DB::selectOne(
            'SELECT @@transaction_isolation AS isolation_level',
        )->isolation_level);
        $scheduleTables = [
            'attendance_location_settings',
            'attendance_shifts',
            'attendance_shift_breaks',
            'attendance_work_schedules',
            'attendance_work_schedule_days',
            'employee_schedule_assignments',
        ];
        $tableMetadata = DB::table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $scheduleTables)
            ->get(['TABLE_NAME', 'ENGINE', 'TABLE_COLLATION'])
            ->keyBy('TABLE_NAME');
        $this->assertCount(count($scheduleTables), $tableMetadata);
        foreach ($scheduleTables as $table) {
            $metadata = $tableMetadata->get($table);
            $this->assertNotNull($metadata);
            $this->assertSame('InnoDB', $metadata->ENGINE);
            $this->assertSame('utf8mb4_unicode_ci', $metadata->TABLE_COLLATION);
        }

        $uniqueIndexes = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('NON_UNIQUE', 0)
            ->whereIn('TABLE_NAME', $scheduleTables)
            ->pluck('INDEX_NAME')
            ->all();
        foreach ([
            'attendance_location_settings_location_unique',
            'attendance_shifts_tenant_code_unique',
            'attendance_shift_breaks_shift_order_unique',
            'attendance_work_schedules_tenant_code_unique',
            'employee_schedule_assignments_occurrence_unique',
        ] as $index) {
            $this->assertContains($index, $uniqueIndexes);
        }

        $scheduleDayPrimaryKeyColumns = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'attendance_work_schedule_days')
            ->where('INDEX_NAME', 'PRIMARY')
            ->orderBy('SEQ_IN_INDEX')
            ->pluck('COLUMN_NAME')
            ->all();
        $this->assertSame(
            ['tenant_id', 'work_schedule_id', 'day_of_week'],
            $scheduleDayPrimaryKeyColumns,
        );

        $indexes = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $scheduleTables)
            ->pluck('INDEX_NAME')
            ->all();
        foreach ([
            'attendance_shifts_tenant_active_name_index',
            'attendance_shift_breaks_shift_index',
            'attendance_work_schedules_tenant_active_name_index',
            'employee_schedule_assignments_employee_dates_index',
            'employee_schedule_assignments_schedule_dates_index',
        ] as $index) {
            $this->assertContains($index, $indexes);
        }

        $this->assertCompositeForeignKey(
            'attendance_location_settings',
            'attendance_location_settings_location_fk',
            ['tenant_id', 'work_location_id'],
            'work_locations',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_shift_breaks',
            'attendance_shift_breaks_shift_fk',
            ['tenant_id', 'shift_id'],
            'attendance_shifts',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_work_schedule_days',
            'attendance_schedule_days_schedule_fk',
            ['tenant_id', 'work_schedule_id'],
            'attendance_work_schedules',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_work_schedule_days',
            'attendance_schedule_days_shift_fk',
            ['tenant_id', 'shift_id'],
            'attendance_shifts',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'employee_schedule_assignments',
            'employee_schedule_assignments_employee_fk',
            ['tenant_id', 'employee_id'],
            'employees',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'employee_schedule_assignments',
            'employee_schedule_assignments_schedule_fk',
            ['tenant_id', 'work_schedule_id'],
            'attendance_work_schedules',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'employee_schedule_assignments',
            'employee_schedule_assignments_actor_fk',
            ['tenant_id', 'created_by_user_id'],
            'tenant_memberships',
            ['tenant_id', 'user_id'],
        );

        $this->assertContains(
            'attendance_schedule_days_schedule_fk',
            DB::table('information_schema.KEY_COLUMN_USAGE')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', 'attendance_work_schedule_days')
                ->whereNotNull('REFERENCED_TABLE_NAME')
                ->pluck('CONSTRAINT_NAME')
                ->all(),
        );
        foreach ([
            ['employee_schedule_assignments', 'effective_to'],
            ['attendance_work_schedule_days', 'shift_id'],
        ] as [$table, $column]) {
            $this->assertSame('YES', DB::table('information_schema.COLUMNS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $table)
                ->where('COLUMN_NAME', $column)
                ->value('IS_NULLABLE'));
        }

        $cleanupBatch = $this->isolateMigrationBatch(self::CLEANUP_MIGRATION);
        $this->runMigrationPath('migrate:rollback', 0, [
            '--batch' => $cleanupBatch,
            '--path' => [self::CLEANUP_MIGRATION],
        ]);
        $attendanceBatch = $this->isolateMigrationBatch(self::ATTENDANCE_MIGRATION);
        $this->runMigrationPath('migrate:rollback', 0, [
            '--batch' => $attendanceBatch,
            '--path' => [self::ATTENDANCE_MIGRATION],
        ]);
        $this->assertFalse(Schema::hasTable('attendance_records'));

        $batch = $this->isolateMigrationBatch();
        $this->runMigrationPath('migrate:rollback', 0, ['--batch' => $batch]);
        foreach ([
            'attendance_location_settings',
            'attendance_shifts',
            'attendance_shift_breaks',
            'attendance_work_schedules',
            'attendance_work_schedule_days',
            'employee_schedule_assignments',
        ] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }

        $this->runMigrationPath('migrate', 0);
        $this->assertTrue(Schema::hasTable('employee_schedule_assignments'));
        $this->runMigrationPath('migrate', 0, ['--path' => [self::ATTENDANCE_MIGRATION]]);
        $this->assertTrue(Schema::hasTable('attendance_records'));
        $this->runMigrationPath('migrate', 0, ['--path' => [self::CLEANUP_MIGRATION]]);

        $tenant = Tenant::factory()->create();
        $shift = AttendanceShift::factory()->forTenant($tenant)->create();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->assertMigrationPathRefused(
            'Cannot roll back attendance scheduling while attendance_work_schedules contains configuration or assignment history.',
        );
        $this->assertDatabaseHas('attendance_shifts', ['id' => $shift->getKey()]);
        $this->assertDatabaseHas('attendance_work_schedules', ['id' => $schedule->getKey()]);
    }

    public function test_mysql_rejects_cross_tenant_schedule_day_relationships(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $shift = AttendanceShift::factory()->forTenant($foreignTenant)->create();
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();

        $this->assertConstraintViolation(fn () => DB::table('attendance_work_schedule_days')->insert([
            'tenant_id' => $tenant->getKey(),
            'work_schedule_id' => $schedule->getKey(),
            'day_of_week' => 1,
            'is_working_day' => true,
            'shift_id' => $shift->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    public function test_mysql_serializes_concurrent_schedule_assignment_updates(): void
    {
        [$tenant, $owner] = $this->createTenantOwner();
        $employee = Employee::factory()->forTenant($tenant)->create();
        $location = WorkLocation::factory()->forTenant($tenant)->create();
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->getKey(),
            'work_location_id' => $location->getKey(),
            'timezone' => 'UTC',
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->getKey(),
            'effective_from' => today()->toDateString(),
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();

        $workers = [
            [
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $employee->getKey(),
                'schedule_id' => (string) $schedule->getKey(),
                'actor_id' => (string) $owner->getKey(),
                'effective_from' => today()->toDateString(),
            ],
            [
                'tenant_id' => (string) $tenant->getKey(),
                'employee_id' => (string) $employee->getKey(),
                'schedule_id' => (string) $schedule->getKey(),
                'actor_id' => (string) $owner->getKey(),
                'effective_from' => today()->toDateString(),
            ],
        ];

        $processes = $this->runConcurrentAssignmentWorkers($workers, (string) $employee->getKey());
        $output = $processes[0]->getOutput().$processes[1]->getOutput();
        $this->assertEqualsCanonicalizing([0, 2], [
            $processes[0]->getExitCode(),
            $processes[1]->getExitCode(),
        ]);
        $this->assertSame(1, substr_count($output, 'RESULT:CREATED'));
        $this->assertSame(1, substr_count($output, 'RESULT:CONFLICT'));
        $this->assertSame(1, DB::table('employee_schedule_assignments')
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->count());
    }

    /**
     * @return array{Tenant, User}
     */
    private function createTenantOwner(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($tenant->getKey(), ['role' => 'owner']);

        return [$tenant, $owner];
    }

    /**
     * @param  callable(): mixed  $attempt
     */
    private function assertConstraintViolation(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a tenant-aware database constraint violation.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0]);
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $referencedColumns
     */
    private function assertCompositeForeignKey(
        string $table,
        string $constraint,
        array $columns,
        string $referencedTable,
        array $referencedColumns,
    ): void {
        $foreignKeyColumns = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->orderBy('ORDINAL_POSITION')
            ->get(['COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']);

        $this->assertSame($columns, $foreignKeyColumns->pluck('COLUMN_NAME')->all());
        $this->assertSame(
            array_fill(0, count($columns), $referencedTable),
            $foreignKeyColumns->pluck('REFERENCED_TABLE_NAME')->all(),
        );
        $this->assertSame(
            $referencedColumns,
            $foreignKeyColumns->pluck('REFERENCED_COLUMN_NAME')->all(),
        );

        foreach ($columns as $index => $column) {
            $localDefinition = DB::table('information_schema.COLUMNS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $table)
                ->where('COLUMN_NAME', $column)
                ->first(['COLUMN_TYPE', 'CHARACTER_SET_NAME', 'COLLATION_NAME']);
            $referencedDefinition = DB::table('information_schema.COLUMNS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $referencedTable)
                ->where('COLUMN_NAME', $referencedColumns[$index])
                ->first(['COLUMN_TYPE', 'CHARACTER_SET_NAME', 'COLLATION_NAME']);

            $this->assertNotNull($localDefinition);
            $this->assertNotNull($referencedDefinition);
            $this->assertSame($referencedDefinition->COLUMN_TYPE, $localDefinition->COLUMN_TYPE);
            $this->assertSame(
                $referencedDefinition->CHARACTER_SET_NAME,
                $localDefinition->CHARACTER_SET_NAME,
            );
            $this->assertSame(
                $referencedDefinition->COLLATION_NAME,
                $localDefinition->COLLATION_NAME,
            );
        }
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
            'SELECT VERSION() AS server_version, DATABASE() AS selected_database, @@port AS server_port, @@datadir AS data_directory, CURRENT_USER() AS authenticated_as',
        );
        $this->assertSame($database['database'], $identity->selected_database);
        $this->assertSame(3307, (int) $identity->server_port);
        $this->assertStringStartsWith('8.4.', (string) $identity->server_version);
        $this->assertSame((string) $database['username'].'@127.0.0.1', $identity->authenticated_as);
        $this->assertStringContainsString('orvanta-phase-3-schedule-', strtolower((string) $identity->data_directory));

        $guard = getenv('ORVANTA_MYSQL_TEST_GUARD');
        $this->assertIsString($guard);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $guard);
        $this->assertSame(
            $guard,
            DB::table('orvanta_mysql_test_guard')->value('guard_value'),
            'Disposable database guard did not match; migrations were not run.',
        );
    }

    private function isolateMigrationBatch(string $path = self::MIGRATION): int
    {
        $batch = (int) DB::table('migrations')->max('batch') + 1;
        $updated = DB::table('migrations')
            ->where('migration', pathinfo($path, PATHINFO_FILENAME))
            ->update(['batch' => $batch]);
        $this->assertSame(1, $updated);

        return $batch;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function runMigrationPath(string $command, int $expectedExitCode, array $options = []): string
    {
        try {
            $exitCode = Artisan::call($command, array_merge([
                '--path' => [self::MIGRATION],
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

    private function assertMigrationPathRefused(string $reason): void
    {
        $batch = $this->isolateMigrationBatch();
        $output = $this->runMigrationPath('migrate:rollback', 1, ['--batch' => $batch]);
        $this->assertStringContainsString($reason, $output);
        $this->assertTrue(Schema::hasTable('employee_schedule_assignments'));
    }

    /**
     * @param  list<array{
     *     tenant_id: string,
     *     employee_id: string,
     *     schedule_id: string,
     *     actor_id: string,
     *     effective_from: string
     * }>  $workers
     * @return list<Process>
     */
    private function runConcurrentAssignmentWorkers(array $workers, string $employeeId): array
    {
        $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$worker = json_decode(getenv('ORVANTA_SCHEDULE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    $tenant = App\Models\Tenant::query()->findOrFail($worker['tenant_id']);
    $actor = App\Models\User::query()->findOrFail((int) $worker['actor_id']);
    app(App\Tenancy\TenantContext::class)->set($tenant);
    app(App\Services\Attendance\AttendanceSchedulingService::class)->assignSchedule(
        $worker['employee_id'],
        [
            'work_schedule_id' => $worker['schedule_id'],
            'effective_from' => $worker['effective_from'],
        ],
        $actor,
    );
    fwrite(STDOUT, "RESULT:CREATED\n");
} catch (Illuminate\Validation\ValidationException $exception) {
    fwrite(STDOUT, "RESULT:CONFLICT\n");
    exit(2);
}
PHP;
        $processes = [];
        foreach ($workers as $worker) {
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
                'ORVANTA_SCHEDULE_WORKER' => json_encode($worker, JSON_THROW_ON_ERROR),
            ];
            $processes[] = new Process([PHP_BINARY, '-r', $script], base_path(), $environment, timeout: 30);
        }

        DB::beginTransaction();
        try {
            $lockedEmployeeIds = Employee::query()
                ->whereKey($employeeId)
                ->lockForUpdate()
                ->pluck('id')
                ->all();
            $this->assertSame([$employeeId], $lockedEmployeeIds);
            foreach ($processes as $process) {
                $process->start();
            }
            $this->waitForWorkers($processes);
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
    private function waitForWorkers(array $processes): void
    {
        $deadline = microtime(true) + 25;
        while (microtime(true) < $deadline) {
            $allReady = true;
            foreach ($processes as $process) {
                if (str_contains($process->getOutput(), "READY\n")) {
                    continue;
                }
                if (! $process->isRunning()) {
                    $this->fail($process->getErrorOutput().$process->getOutput());
                }
                $allReady = false;
            }
            if ($allReady) {
                return;
            }
            usleep(10000);
        }

        $this->fail('Concurrent schedule assignment workers did not reach the row-lock barrier.');
    }
}
