<?php

namespace Tests\Integration;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocationSetting;
use App\Models\AttendancePhoto;
use App\Models\AttendancePolicy;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\AttendanceCommandService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class AttendanceEngineMySqlIntegrationTest extends TestCase
{
    private ?string $privateRoot = null;

    private const TEST_DATABASE_PREFIX = 'orvanta_phase3_att_';

    private const MIGRATION = 'database/migrations/2026_11_12_162114_create_attendance_engine_tables.php';

    private const CLEANUP_MIGRATION = 'database/migrations/2026_11_12_215313_create_attendance_photo_cleanup_intents_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORVANTA_MYSQL_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ORVANTA_MYSQL_INTEGRATION=1 to enable disposable MySQL integration tests.');
        }

        $this->assertIsolatedMySqlTarget();
        config(['filesystems.attendance_selfie_host' => gethostname()]);
        $this->privateRoot = storage_path('framework/testing/attendance-integration-'.Str::uuid());
        if (File::exists($this->privateRoot) || ! File::makeDirectory($this->privateRoot, 0700, true)) {
            throw new \RuntimeException('Unable to create the isolated attendance integration storage.');
        }
        config(['filesystems.disks.hr-private.root' => $this->privateRoot.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'hr-core']);
        Storage::forgetDisk('hr-private');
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

    protected function tearDown(): void
    {
        if ($this->privateRoot !== null && File::isDirectory($this->privateRoot)
            && ! File::deleteDirectory($this->privateRoot)) {
            throw new \RuntimeException('Unable to remove the isolated attendance integration storage.');
        }

        parent::tearDown();
    }

    public function test_mysql_migration_has_expected_metadata_and_safe_rollback_reapply(): void
    {
        $this->assertSame(
            'REPEATABLE-READ',
            DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level,
        );
        $tables = [
            'attendance_policies',
            'attendance_records',
            'attendance_events',
            'attendance_photos',
            'attendance_photo_access_events',
            'attendance_idempotency_keys',
            'attendance_configuration_events',
        ];
        $metadata = DB::table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', $tables)
            ->get(['TABLE_NAME', 'ENGINE', 'TABLE_COLLATION'])
            ->keyBy('TABLE_NAME');
        $this->assertCount(count($tables), $metadata);
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $metadata->get($table)->ENGINE);
            $this->assertSame('utf8mb4_unicode_ci', $metadata->get($table)->TABLE_COLLATION);
        }

        $indexes = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', [
                'attendance_records',
                'attendance_events',
                'attendance_photos',
                'attendance_photo_access_events',
                'attendance_idempotency_keys',
                'employee_assignments',
            ])
            ->pluck('INDEX_NAME')
            ->all();
        foreach ([
            'attendance_records_employee_work_date_unique',
            'attendance_events_record_punch_slot_unique',
            'attendance_photo_access_photo_time_index',
            'attendance_photos_storage_path_index',
            'attendance_idempotency_employee_key_unique',
            'employee_assignments_attendance_record_unique',
        ] as $index) {
            $this->assertContains($index, $indexes);
        }

        $checks = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->whereIn('TABLE_NAME', [
                'attendance_records',
                'attendance_events',
                'attendance_photos',
                'attendance_policies',
            ])
            ->pluck('CONSTRAINT_NAME')
            ->all();
        foreach ([
            'attendance_records_values_check',
            'attendance_events_punch_slot_check',
            'attendance_events_coordinates_check',
            'attendance_photos_size_check',
            'attendance_policies_bounds_check',
        ] as $constraint) {
            $this->assertContains($constraint, $checks);
        }

        $this->assertCompositeForeignKey(
            'attendance_records',
            'attendance_records_hr_assignment_fk',
            ['tenant_id', 'employee_assignment_id', 'employee_id', 'work_location_id'],
            'employee_assignments',
            ['tenant_id', 'id', 'employee_id', 'work_location_id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_records',
            'attendance_records_schedule_assignment_fk',
            ['tenant_id', 'employee_schedule_assignment_id', 'employee_id', 'work_schedule_id'],
            'employee_schedule_assignments',
            ['tenant_id', 'id', 'employee_id', 'work_schedule_id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_records',
            'attendance_records_schedule_day_fk',
            ['tenant_id', 'work_schedule_id', 'schedule_day_of_week', 'shift_id'],
            'attendance_work_schedule_days',
            ['tenant_id', 'work_schedule_id', 'day_of_week', 'shift_id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_events',
            'attendance_events_record_fk',
            ['tenant_id', 'attendance_record_id'],
            'attendance_records',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_photos',
            'attendance_photos_event_fk',
            ['tenant_id', 'attendance_event_id'],
            'attendance_events',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_photo_cleanup_intents',
            'attendance_photo_cleanup_intents_tenant_id_foreign',
            ['tenant_id'],
            'tenants',
            ['id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_photo_access_events',
            'attendance_photo_access_photo_fk',
            ['tenant_id', 'attendance_photo_id'],
            'attendance_photos',
            ['tenant_id', 'id'],
        );
        $this->assertCompositeForeignKey(
            'attendance_photo_access_events',
            'attendance_photo_access_actor_fk',
            ['tenant_id', 'actor_user_id'],
            'tenant_memberships',
            ['tenant_id', 'user_id'],
        );

        $this->assertSame('date', DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'attendance_records')
            ->where('COLUMN_NAME', 'work_date')
            ->value('DATA_TYPE'));
        $this->assertSame('datetime(6)', strtolower((string) DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'attendance_events')
            ->where('COLUMN_NAME', 'occurred_at')
            ->value('COLUMN_TYPE')));
        $this->assertSame('json', DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'attendance_records')
            ->where('COLUMN_NAME', 'rule_snapshot')
            ->value('DATA_TYPE'));
        $this->assertSame('YES', DB::table('information_schema.COLUMNS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'attendance_records')
            ->where('COLUMN_NAME', 'scheduled_end_at')
            ->value('IS_NULLABLE'));

        $cleanupBatch = $this->isolateMigrationBatch(self::CLEANUP_MIGRATION);
        $this->runMigrationPath('migrate:rollback', 0, [
            '--batch' => $cleanupBatch,
            '--path' => [self::CLEANUP_MIGRATION],
        ]);
        $batch = $this->isolateMigrationBatch();
        $this->runMigrationPath('migrate:rollback', 0, ['--batch' => $batch]);
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertFalse(in_array('employee_assignments_attendance_record_unique', DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'employee_assignments')
            ->pluck('INDEX_NAME')
            ->all(), true));

        $this->runMigrationPath('migrate', 0);
        $this->assertTrue(Schema::hasTable('attendance_records'));
        $this->runMigrationPath('migrate', 0, ['--path' => [self::CLEANUP_MIGRATION]]);

        $tenant = Tenant::factory()->create();
        AttendancePolicy::query()->create([
            'tenant_id' => $tenant->getKey(),
            'max_gps_accuracy_meters' => 50,
            'capture_freshness_seconds' => 120,
            'early_clock_in_minutes' => 60,
            'late_clock_in_cutoff_minutes' => 240,
            'missing_clock_out_grace_minutes' => 120,
            'selfie_max_bytes' => 5242880,
        ]);
        $batch = $this->isolateMigrationBatch();
        $output = $this->runMigrationPath('migrate:rollback', 1, ['--batch' => $batch]);
        $this->assertStringContainsString(
            'attendance_policies contains attendance or configuration history',
            $output,
        );
        $this->assertTrue(Schema::hasTable('attendance_records'));
    }

    public function test_mysql_cleanup_intents_enforce_tenant_path_and_rollback_guards(): void
    {
        $tenant = Tenant::factory()->create();
        $path = "attendance/{$tenant->id}/".Str::uuid().'.jpg';
        $row = [
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'storage_path' => $path,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        DB::table('attendance_photo_cleanup_intents')->insert($row);
        $duplicate = array_merge($row, ['id' => (string) Str::uuid()]);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_photo_cleanup_intents')->insert($duplicate),
            '23000',
            1062,
        );
        $foreign = array_merge($row, [
            'id' => (string) Str::uuid(),
            'tenant_id' => (string) Str::uuid(),
            'storage_path' => 'attendance/'.Str::uuid().'/'.Str::uuid().'.jpg',
        ]);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_photo_cleanup_intents')->insert($foreign),
            '23000',
            1452,
        );

        $migration = require base_path(self::CLEANUP_MIGRATION);
        try {
            $migration->down();
            $this->fail('Rollback should reject pending photo cleanup intents.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('cleanup intents exist', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('attendance_photo_cleanup_intents'));
    }

    public function test_mysql_enforces_occurrence_event_photo_and_tenant_constraints(): void
    {
        $fixture = $this->createScheduleFixture();
        $record = $this->createRecord($fixture);
        $duplicateOccurrence = array_merge($record->getAttributes(), [
            'id' => (string) Str::uuid(),
        ]);
        unset($duplicateOccurrence['created_at'], $duplicateOccurrence['updated_at']);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_records')->insert($duplicateOccurrence),
            '23000',
            1062,
        );

        $this->assertConstraintViolation(fn () => DB::table('attendance_records')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $fixture['tenant']->getKey(),
            'employee_id' => (string) Str::uuid(),
            'work_date' => $fixture['workDate'],
            'schedule_day_of_week' => $fixture['weekday'],
            'status' => 'scheduled',
            'employee_assignment_id' => $fixture['employeeAssignment']->getKey(),
            'employee_schedule_assignment_id' => $fixture['scheduleAssignment']->getKey(),
            'work_schedule_id' => $fixture['schedule']->getKey(),
            'shift_id' => $fixture['shift']->getKey(),
            'work_location_id' => $fixture['location']->getKey(),
            'timezone' => 'UTC',
            'location_latitude' => -6.2,
            'location_longitude' => 106.8167,
            'geofence_radius_meters' => 250,
            'shift_kind' => 'fixed',
            'rule_snapshot' => json_encode([]),
        ]), '23000', 1452);

        $validEvent = [
            'id' => (string) Str::uuid(),
            'tenant_id' => $fixture['tenant']->getKey(),
            'attendance_record_id' => $record->getKey(),
            'event_type' => 'clocked_in',
            'punch_slot' => 'clock_in',
            'actor_user_id' => null,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'accuracy_meters' => 10,
            'distance_meters' => 0,
            'geofence_result' => 'inside',
        ];
        DB::table('attendance_events')->insert($validEvent);
        $duplicatePunch = array_merge($validEvent, ['id' => (string) Str::uuid()]);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_events')->insert($duplicatePunch),
            '23000',
            1062,
        );

        $invalidSlot = array_merge($validEvent, [
            'id' => (string) Str::uuid(),
            'event_type' => 'clocked_in',
            'punch_slot' => 'clock_out',
        ]);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_events')->insert($invalidSlot),
            'HY000',
            3819,
        );
        $invalidCoordinates = array_merge($validEvent, [
            'id' => (string) Str::uuid(),
            'event_type' => 'scheduled',
            'punch_slot' => null,
            'latitude' => 90.1,
        ]);
        $this->assertConstraintViolation(
            fn () => DB::table('attendance_events')->insert($invalidCoordinates),
            'HY000',
            3819,
        );

        $photoEventId = (string) Str::uuid();
        DB::table('attendance_events')->insert([
            'id' => $photoEventId,
            'tenant_id' => $fixture['tenant']->getKey(),
            'attendance_record_id' => $record->getKey(),
            'event_type' => 'scheduled',
            'punch_slot' => null,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertConstraintViolation(fn () => DB::table('attendance_photos')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $fixture['tenant']->getKey(),
            'attendance_event_id' => $photoEventId,
            'storage_path' => 'attendance/private.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 5242881,
            'sha256' => str_repeat('a', 64),
            'width' => 100,
            'height' => 100,
            'uploaded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]), 'HY000', 3819);
    }

    public function test_mysql_serializes_concurrent_identical_clock_in_requests(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = tempnam(sys_get_temp_dir(), 'orvanta-attendance-test-');
        $image = imagecreatetruecolor(8, 8);
        imagejpeg($image, $imagePath, 90);
        imagedestroy($image);

        $capturedAt = Carbon::now('UTC')->subSeconds(2)->toIso8601String();
        $worker = [
            'tenant_id' => (string) $fixture['tenant']->getKey(),
            'user_id' => (string) $fixture['user']->getKey(),
            'key' => 'mysql-concurrent-clock-in',
            'photo_path' => $imagePath,
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'accuracy_meters' => 10,
            'captured_at' => $capturedAt,
        ];
        $processes = [
            $this->newClockWorker($worker),
            $this->newClockWorker($worker),
        ];

        try {
            DB::beginTransaction();
            try {
                Employee::query()
                    ->whereKey($fixture['employee']->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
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
            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertEqualsCanonicalizing([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ]);
            $this->assertSame(1, substr_count($output, 'RESULT:201'));
            $this->assertSame(1, substr_count($output, 'RESULT:200'));
            $this->assertSame(1, AttendanceRecord::query()->count());
            $this->assertSame(2, AttendanceEvent::query()->count());
            $this->assertSame(1, DB::table('attendance_idempotency_keys')
                ->where('tenant_id', $fixture['tenant']->getKey())
                ->where('employee_id', $fixture['employee']->getKey())
                ->count());
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_retries_a_transaction_after_photo_storage_without_leaving_an_orphan(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $input = $this->clockWorkerPayload($fixture, $imagePath, 'mysql-retry-after-photo');
        $file = new UploadedFile($imagePath, 'clock.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);
        $event = 'eloquent.creating: '.AttendancePhoto::class;
        $attempts = 0;
        $rolledBackPath = null;
        app(TenantContext::class)->set($fixture['tenant']);

        Event::listen($event, function () use (&$attempts, &$rolledBackPath, $fixture): void {
            $files = Storage::disk('hr-private')->allFiles("attendance/{$fixture['tenant']->getKey()}");
            $this->assertCount(1, $files);
            $attempts++;
            if ($attempts === 1) {
                $rolledBackPath = $files[0];
                throw new \RuntimeException('Deadlock found when trying to get lock');
            }

            $this->assertSame($rolledBackPath, $files[0]);
        });

        try {
            $service = app(AttendanceCommandService::class);
            $result = $service->clockIn($fixture['user'], $fixture['tenant'], $input, $file, $input['key']);
            $this->assertSame(201, $result['status']);
            $this->assertSame(2, $attempts);
            $retry = $service->clockIn($fixture['user'], $fixture['tenant'], $input, $file, $input['key']);
            $this->assertSame(200, $retry['status']);
            $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
            $this->assertCount(1, Storage::disk('hr-private')->allFiles("attendance/{$fixture['tenant']->getKey()}"));
        } finally {
            Event::forget($event);
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_serializes_concurrent_clock_in_requests_with_different_keys(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $worker = $this->clockWorkerPayload($fixture, $imagePath);
        $processes = [
            $this->newClockWorker(array_merge($worker, ['key' => 'mysql-clock-in-distinct-a'])),
            $this->newClockWorker(array_merge($worker, ['key' => 'mysql-clock-in-distinct-b'])),
        ];

        try {
            $this->runWorkersBehindEmployeeLocks($processes, [$fixture['employee']]);

            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertSame([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ], $processes[0]->getErrorOutput().$processes[0]->getOutput()
                .$processes[1]->getErrorOutput().$processes[1]->getOutput());
            $this->assertSame(1, substr_count($output, 'RESULT:201'));
            $this->assertSame(1, substr_count($output, 'RESULT:OCCURRENCE_ALREADY_EXISTS'));
            $this->assertSame(1, substr_count($output, 'STATUS:201'));
            $this->assertSame(1, substr_count($output, 'STATUS:409'));
            $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_rejects_concurrent_same_key_with_different_device_payloads(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $worker = $this->clockWorkerPayload($fixture, $imagePath, 'mysql-two-devices');
        $processes = [
            $this->newClockWorker(array_merge($worker, ['device_id' => 'device-a'])),
            $this->newClockWorker(array_merge($worker, ['device_id' => 'device-b'])),
        ];

        try {
            $this->runWorkersBehindEmployeeLocks($processes, [$fixture['employee']]);
            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertSame([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ], $processes[0]->getErrorOutput().$processes[1]->getErrorOutput());
            $this->assertSame(1, substr_count($output, 'RESULT:201'));
            $this->assertSame(1, substr_count($output, 'RESULT:IDEMPOTENCY_KEY_REUSED'));
            $this->assertSame(1, substr_count($output, 'STATUS:409'));
            $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_serializes_concurrent_identical_clock_out_requests_idempotently(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $seedProcess = $this->newClockWorker(array_merge(
            $this->clockWorkerPayload($fixture, $imagePath, 'mysql-clock-out-seed'),
            ['action' => 'clock_in'],
        ));

        try {
            $this->runClockWorker($seedProcess);
            $worker = array_merge(
                $this->clockWorkerPayload($fixture, $imagePath, 'mysql-clock-out-same-key'),
                ['action' => 'clock_out'],
            );
            $processes = [
                $this->newClockWorker($worker),
                $this->newClockWorker($worker),
            ];
            $this->runWorkersBehindEmployeeLocks($processes, [$fixture['employee']]);

            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertSame([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ]);
            $this->assertSame(2, substr_count($output, 'RESULT:200'));
            $this->assertSame(2, substr_count($output, 'STATUS:200'));
            $this->assertConcurrentAttendanceState($fixture, 'completed', 3, 1, 1, 2);
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_serializes_concurrent_clock_out_requests_with_different_keys(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $seedProcess = $this->newClockWorker(array_merge(
            $this->clockWorkerPayload($fixture, $imagePath, 'mysql-clock-out-seed'),
            ['action' => 'clock_in'],
        ));

        try {
            $this->runClockWorker($seedProcess);
            $worker = array_merge(
                $this->clockWorkerPayload($fixture, $imagePath),
                ['action' => 'clock_out'],
            );
            $processes = [
                $this->newClockWorker(array_merge($worker, ['key' => 'mysql-clock-out-distinct-a'])),
                $this->newClockWorker(array_merge($worker, ['key' => 'mysql-clock-out-distinct-b'])),
            ];
            $this->runWorkersBehindEmployeeLocks($processes, [$fixture['employee']]);

            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertSame([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ]);
            $this->assertSame(1, substr_count($output, 'RESULT:200'));
            $this->assertSame(1, substr_count($output, 'RESULT:NOT_CLOCKED_IN'));
            $this->assertSame(1, substr_count($output, 'STATUS:200'));
            $this->assertSame(1, substr_count($output, 'STATUS:409'));
            $this->assertConcurrentAttendanceState($fixture, 'completed', 3, 1, 1, 2);
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_serializes_mixed_concurrent_clock_in_and_clock_out_requests(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $clockIn = $this->newClockWorker(array_merge(
            $this->clockWorkerPayload($fixture, $imagePath, 'mysql-mixed-clock-in'),
            ['action' => 'clock_in'],
        ));
        $clockOut = $this->newClockWorker(array_merge(
            $this->clockWorkerPayload($fixture, $imagePath, 'mysql-mixed-clock-out'),
            ['action' => 'clock_out'],
        ));
        $processes = [$clockIn, $clockOut];

        try {
            $this->runWorkersBehindEmployeeLocks($processes, [$fixture['employee']]);

            $this->assertSame([0, 0], [
                $clockIn->getExitCode(),
                $clockOut->getExitCode(),
            ]);
            $this->assertSame(1, substr_count($clockIn->getOutput(), 'RESULT:201'));
            $this->assertSame(1, substr_count($clockIn->getOutput(), 'STATUS:201'));

            if (str_contains($clockOut->getOutput(), 'RESULT:200')) {
                $this->assertSame(1, substr_count($clockOut->getOutput(), 'STATUS:200'));
                $this->assertConcurrentAttendanceState($fixture, 'completed', 3, 1, 1, 2);
            } else {
                $this->assertSame(1, substr_count($clockOut->getOutput(), 'RESULT:NOT_CLOCKED_IN'));
                $this->assertSame(1, substr_count($clockOut->getOutput(), 'STATUS:409'));
                $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
            }
        } finally {
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_keeps_concurrent_same_key_clock_ins_independent_across_tenants(): void
    {
        $fixtures = [
            $this->createScheduleFixture(),
            $this->createScheduleFixture(),
        ];
        $imagePaths = [
            $this->createConcurrencyPhoto(),
            $this->createConcurrencyPhoto(),
        ];
        $processes = [];
        foreach ($fixtures as $index => $fixture) {
            $worker = array_merge(
                $this->clockWorkerPayload($fixture, $imagePaths[$index], 'mysql-cross-tenant-same-key'),
                ['action' => 'clock_in'],
            );
            $processes[] = $this->newClockWorker($worker);
        }

        try {
            $this->runWorkersBehindEmployeeLocks($processes, [
                $fixtures[0]['employee'],
                $fixtures[1]['employee'],
            ]);

            $output = $processes[0]->getOutput().$processes[1]->getOutput();
            $this->assertSame([0, 0], [
                $processes[0]->getExitCode(),
                $processes[1]->getExitCode(),
            ], $processes[0]->getErrorOutput().$processes[0]->getOutput()
                .$processes[1]->getErrorOutput().$processes[1]->getOutput());
            $this->assertSame(2, substr_count($output, 'RESULT:201'));
            $this->assertSame(2, substr_count($output, 'STATUS:201'));
            foreach ($fixtures as $fixture) {
                $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
            }
        } finally {
            foreach ($fixtures as $index => $fixture) {
                $this->removeConcurrencyArtifacts($imagePaths[$index], $fixture);
            }
        }
    }

    public function test_mysql_parallel_http_retries_do_not_duplicate_clock_in_or_clock_out(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $token = $fixture['user']->createToken('attendance-http-test')->plainTextToken;
        $servers = [];

        try {
            $servers[] = $this->startHttpServer();
            $servers[] = $this->startHttpServer();
            $payload = $this->clockWorkerPayload($fixture, $imagePath, 'http-clock-in-retry');
            $responses = $this->runParallelHttpCommands($servers, $fixture, $token, $payload, 'clock-in');
            $this->assertEqualsCanonicalizing([200, 201], array_column($responses, 'status'));
            $this->assertSame($responses[0]['body']['data']['id'], $responses[1]['body']['data']['id']);
            $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
            $this->assertConcurrentPhotoState($fixture, 1);

            $payload['key'] = 'http-clock-out-retry';
            $payload['captured_at'] = Carbon::now('UTC')->subSeconds(2)->toIso8601String();
            $responses = $this->runParallelHttpCommands($servers, $fixture, $token, $payload, 'clock-out');
            $this->assertSame([200, 200], array_column($responses, 'status'));
            $this->assertSame($responses[0]['body']['data']['id'], $responses[1]['body']['data']['id']);
            $this->assertConcurrentAttendanceState($fixture, 'completed', 3, 1, 1, 2);
            $this->assertConcurrentPhotoState($fixture, 2);
        } finally {
            foreach ($servers as [$server]) {
                $server->stop();
            }
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    public function test_mysql_parallel_http_clock_ins_with_different_keys_conflict(): void
    {
        $fixture = $this->createScheduleFixture();
        $imagePath = $this->createConcurrencyPhoto();
        $token = $fixture['user']->createToken('attendance-http-test')->plainTextToken;
        $servers = [];

        try {
            $servers[] = $this->startHttpServer();
            $servers[] = $this->startHttpServer();
            $payload = $this->clockWorkerPayload($fixture, $imagePath, 'http-clock-in-first');
            $responses = $this->runParallelHttpCommands(
                $servers,
                $fixture,
                $token,
                $payload,
                'clock-in',
                ['key' => 'http-clock-in-second'],
            );
            $this->assertEqualsCanonicalizing([201, 409], array_column($responses, 'status'));
            $conflicts = array_values(array_filter($responses, fn (array $response): bool => $response['status'] === 409));
            $this->assertSame('OCCURRENCE_ALREADY_EXISTS', $conflicts[0]['body']['code']);
            $this->assertConcurrentAttendanceState($fixture, 'clocked_in', 2, 1, 0, 1);
            $this->assertConcurrentPhotoState($fixture, 1);
        } finally {
            foreach ($servers as [$server]) {
                $server->stop();
            }
            $this->removeConcurrencyArtifacts($imagePath, $fixture);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createScheduleFixture(): array
    {
        $now = Carbon::now('UTC');
        $workDate = $now->toDateString();
        $start = $now->copy()->addMinutes(10);
        $end = $start->copy()->addHours(8);
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create(['email_verified_at' => $now]);
        $owner->tenants()->attach($tenant->getKey(), ['role' => 'owner']);
        $user = User::factory()->create(['email_verified_at' => $now]);
        $user->tenants()->attach($tenant->getKey(), ['role' => 'employee']);
        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => Carbon::parse($workDate)->subYear()->toDateString(),
        ]);
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'user_id' => $user->getKey(),
            'effective_from' => Carbon::parse($workDate)->subYear()->toDateString(),
            'created_by_user_id' => $owner->getKey(),
        ]);
        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'geofence_radius_meters' => 250,
            'is_active' => true,
        ]);
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->getKey(),
            'work_location_id' => $location->getKey(),
            'timezone' => 'UTC',
        ]);
        $employeeAssignment = EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->getKey(),
            'effective_from' => Carbon::parse($workDate)->subYear()->toDateString(),
        ]);
        $shift = AttendanceShift::factory()->forTenant($tenant)->create([
            'start_time' => $start->format('H:i:s'),
            'end_time' => $end->format('H:i:s'),
            'ends_next_day' => $end->toDateString() !== $start->toDateString(),
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $weekday = $now->isoWeekday();
        for ($day = 1; $day <= 7; $day++) {
            DB::table('attendance_work_schedule_days')->insert([
                'tenant_id' => $tenant->getKey(),
                'work_schedule_id' => $schedule->getKey(),
                'day_of_week' => $day,
                'is_working_day' => true,
                'shift_id' => $shift->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $scheduleAssignment = EmployeeScheduleAssignment::query()->create([
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'work_schedule_id' => $schedule->getKey(),
            'effective_from' => Carbon::parse($workDate)->subYear()->toDateString(),
        ]);

        return compact(
            'tenant',
            'owner',
            'user',
            'employee',
            'location',
            'employeeAssignment',
            'shift',
            'schedule',
            'scheduleAssignment',
            'workDate',
            'weekday',
        );
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function createRecord(array $fixture): AttendanceRecord
    {
        $now = Carbon::now('UTC');

        return AttendanceRecord::query()->create([
            'tenant_id' => $fixture['tenant']->getKey(),
            'employee_id' => $fixture['employee']->getKey(),
            'work_date' => $fixture['workDate'],
            'schedule_day_of_week' => $fixture['weekday'],
            'status' => 'scheduled',
            'employee_assignment_id' => $fixture['employeeAssignment']->getKey(),
            'employee_schedule_assignment_id' => $fixture['scheduleAssignment']->getKey(),
            'work_schedule_id' => $fixture['schedule']->getKey(),
            'shift_id' => $fixture['shift']->getKey(),
            'work_location_id' => $fixture['location']->getKey(),
            'timezone' => 'UTC',
            'location_latitude' => -6.2,
            'location_longitude' => 106.8167,
            'geofence_radius_meters' => 250,
            'shift_kind' => 'fixed',
            'scheduled_start_at' => $now->toDateTimeString(),
            'scheduled_end_at' => $now->copy()->addHours(8)->toDateTimeString(),
            'rule_snapshot' => [],
        ]);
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

        $identity = DB::selectOne(
            'SELECT VERSION() AS server_version, DATABASE() AS selected_database, @@port AS server_port, @@datadir AS data_directory, CURRENT_USER() AS authenticated_as',
        );
        $this->assertSame($database['database'], $identity->selected_database);
        $this->assertSame(3307, (int) $identity->server_port);
        $this->assertStringStartsWith('8.4.', (string) $identity->server_version);
        $this->assertSame((string) $database['username'].'@127.0.0.1', $identity->authenticated_as);
        $this->assertStringContainsString('orvanta-phase-3-attendance-', strtolower((string) $identity->data_directory));

        $guard = getenv('ORVANTA_MYSQL_TEST_GUARD');
        $this->assertIsString($guard);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $guard);
        $this->assertSame(
            $guard,
            DB::table('orvanta_mysql_test_guard')->value('guard_value'),
            'Disposable database guard did not match; migrations were not run.',
        );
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
        $rows = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->orderBy('ORDINAL_POSITION')
            ->get(['COLUMN_NAME', 'REFERENCED_TABLE_NAME', 'REFERENCED_COLUMN_NAME']);
        $this->assertSame($columns, $rows->pluck('COLUMN_NAME')->all());
        $this->assertSame(
            array_fill(0, count($columns), $referencedTable),
            $rows->pluck('REFERENCED_TABLE_NAME')->all(),
        );
        $this->assertSame($referencedColumns, $rows->pluck('REFERENCED_COLUMN_NAME')->all());
    }

    private function assertConstraintViolation(callable $attempt, string $sqlState, int $errorCode): void
    {
        try {
            $attempt();
            $this->fail('Expected an attendance schema constraint violation.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0], $exception->getMessage());
            $this->assertSame($errorCode, $exception->errorInfo[1], $exception->getMessage());
        }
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

    /**
     * @param  array<string, string|float>  $worker
     */
    private function newClockWorker(array $worker): Process
    {
        $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.hr-private.root' => getenv('ORVANTA_ATTENDANCE_STORAGE_ROOT')]);
$worker = json_decode(getenv('ORVANTA_ATTENDANCE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
$tenant = App\Models\Tenant::query()->findOrFail($worker['tenant_id']);
$app->make(App\Tenancy\TenantContext::class)->set($tenant);
$user = App\Models\User::query()->findOrFail((int) $worker['user_id']);
$file = new Illuminate\Http\UploadedFile($worker['photo_path'], 'clock.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);
$input = [
    'latitude' => $worker['latitude'],
    'longitude' => $worker['longitude'],
    'accuracy_meters' => $worker['accuracy_meters'],
    'captured_at' => $worker['captured_at'],
];
if (isset($worker['device_id'])) {
    $input['device_id'] = $worker['device_id'];
}
try {
    $service = app(App\Services\Attendance\AttendanceCommandService::class);
    if (($worker['action'] ?? 'clock_in') === 'clock_out') {
        $result = $service->clockOut($user, $tenant, $input, $file, $worker['key']);
    } else {
        $result = $service->clockIn($user, $tenant, $input, $file, $worker['key']);
    }
    fwrite(STDOUT, 'RESULT:'.$result['status']."\n");
    fwrite(STDOUT, 'STATUS:'.$result['status']."\n");
} catch (App\Services\Attendance\AttendanceCommandException $exception) {
    fwrite(STDOUT, 'RESULT:'.$exception->errorCode."\n");
    fwrite(STDOUT, 'STATUS:'.$exception->statusCode."\n");
}
PHP;
        $database = config('database.connections.mysql');

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) ($database['password'] ?? ''),
            'DB_URL' => '',
            'ATTENDANCE_SELFIE_HOST' => (string) gethostname(),
            'ORVANTA_ATTENDANCE_STORAGE_ROOT' => Storage::disk('hr-private')->path(''),
            'ORVANTA_ATTENDANCE_WORKER' => json_encode($worker, JSON_THROW_ON_ERROR),
        ], timeout: 45);
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, string|float>
     */
    private function clockWorkerPayload(array $fixture, string $imagePath, string $key = 'mysql-clock-request'): array
    {
        return [
            'tenant_id' => (string) $fixture['tenant']->getKey(),
            'user_id' => (string) $fixture['user']->getKey(),
            'key' => $key,
            'photo_path' => $imagePath,
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'accuracy_meters' => 10,
            'captured_at' => Carbon::now('UTC')->subSeconds(2)->toIso8601String(),
        ];
    }

    private function createConcurrencyPhoto(): string
    {
        $imagePath = tempnam(sys_get_temp_dir(), 'orvanta-attendance-test-');
        if ($imagePath === false) {
            throw new \RuntimeException('A temporary concurrency-test image could not be created.');
        }
        $image = imagecreatetruecolor(8, 8);
        if ($image === false) {
            unlink($imagePath);
            throw new \RuntimeException('A concurrency-test image could not be initialized.');
        }
        if (! imagejpeg($image, $imagePath, 90)) {
            imagedestroy($image);
            unlink($imagePath);
            throw new \RuntimeException('A concurrency-test image could not be written.');
        }
        imagedestroy($image);

        return $imagePath;
    }

    private function runClockWorker(Process $process): void
    {
        $process->start();
        $this->waitForWorkers([$process]);
        $process->wait();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame(1, substr_count($process->getOutput(), 'RESULT:201'));
        $this->assertSame(1, substr_count($process->getOutput(), 'STATUS:201'));
    }

    /** @return array{Process, int} */
    private function startHttpServer(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new \RuntimeException("Unable to reserve a loopback port: {$errorCode} {$errorMessage}");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if ($address === false || ! preg_match('/:(\d+)$/', $address, $matches)) {
            throw new \RuntimeException('Unable to determine the loopback port.');
        }
        $port = (int) $matches[1];
        $database = config('database.connections.mysql');
        $router = $this->privateRoot.DIRECTORY_SEPARATOR.'http-router.php';
        File::put($router, <<<'PHP'
<?php
$_ENV['LARAVEL_STORAGE_PATH'] = getenv('LARAVEL_STORAGE_PATH');
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
$root = str_replace('\\', '/', rtrim(config('filesystems.disks.hr-private.root'), '\\/'));
$expected = str_replace('\\', '/', rtrim(getenv('ORVANTA_ATTENDANCE_STORAGE_ROOT'), '\\/'));
if ($root !== $expected || app()->environment() !== 'testing'
    || config('database.default') !== 'mysql'
    || config('database.connections.mysql.database') !== getenv('DB_DATABASE')
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || (string) config('database.connections.mysql.port') !== '3307') {
    http_response_code(500);
    exit('The HTTP test server failed its isolation preflight.');
}
$app->handleRequest(Illuminate\Http\Request::capture());
PHP);
        $server = new Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:{$port}", '-t', 'public', $router], base_path(), [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'APP_CONFIG_CACHE' => 'bootstrap/cache/attendance-http-'.Str::uuid().'.php',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $database['host'],
            'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'],
            'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) ($database['password'] ?? ''),
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LARAVEL_STORAGE_PATH' => $this->privateRoot,
            'ORVANTA_ATTENDANCE_STORAGE_ROOT' => Storage::disk('hr-private')->path(''),
            'ATTENDANCE_SELFIE_HOST' => (string) gethostname(),
        ], timeout: null);
        $server->start();
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            if (! $server->isRunning()) {
                throw new \RuntimeException('The isolated HTTP server failed: '.$server->getErrorOutput());
            }
            if (str_contains($server->getErrorOutput(), 'Development Server') && str_contains($server->getErrorOutput(), 'started')) {
                return [$server, $port];
            }
            usleep(10000);
        }
        $server->stop();
        throw new \RuntimeException('The isolated HTTP server did not start.');
    }

    /**
     * @param  list<array{Process, int}>  $servers
     * @param  array<string, mixed>  $fixture
     * @param  array<string, string|float>  $payload
     * @param  array<string, string>  $secondOverrides
     * @return list<array{status: int, body: array<string, mixed>}>
     */
    private function runParallelHttpCommands(
        array $servers,
        array $fixture,
        string $token,
        array $payload,
        string $action,
        array $secondOverrides = [],
    ): array {
        $script = <<<'PHP'
$data = json_decode(getenv('ORVANTA_HTTP_TEST'), true, flags: JSON_THROW_ON_ERROR);
$request = curl_init($data['url']);
curl_setopt_array($request, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 35,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Authorization: Bearer '.$data['token'],
        'X-Tenant-ID: '.$data['tenant_id'],
        'Idempotency-Key: '.$data['key'],
    ],
    CURLOPT_POSTFIELDS => [
        'latitude' => (string) $data['latitude'],
        'longitude' => (string) $data['longitude'],
        'accuracy_meters' => (string) $data['accuracy_meters'],
        'captured_at' => $data['captured_at'],
        'selfie' => new CURLFile($data['photo_path'], 'image/jpeg', 'clock.jpg'),
    ],
]);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
$body = curl_exec($request);
if ($body === false) {
    fwrite(STDERR, curl_error($request));
    exit(1);
}
echo json_encode(['status' => curl_getinfo($request, CURLINFO_RESPONSE_CODE), 'body' => json_decode($body, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
PHP;
        $clients = [];
        foreach ($servers as $index => [, $port]) {
            $data = array_merge($payload, $index === 1 ? $secondOverrides : [], [
                'url' => "http://127.0.0.1:{$port}/api/v1/attendance/me/{$action}",
                'token' => $token,
            ]);
            $clients[] = new Process([PHP_BINARY, '-r', $script], base_path(), [
                'ORVANTA_HTTP_TEST' => json_encode($data, JSON_THROW_ON_ERROR),
            ], timeout: 45);
        }

        DB::beginTransaction();
        try {
            Employee::query()->whereKey($fixture['employee']->getKey())->lockForUpdate()->firstOrFail();
            foreach ($servers as [$server]) {
                $server->clearErrorOutput();
            }
            foreach ($clients as $client) {
                $client->start();
            }
            $this->waitForWorkers($clients);
            $deadline = microtime(true) + 15;
            foreach ($servers as [$server]) {
                while (! str_contains($server->getErrorOutput(), 'Accepted')) {
                    if (! $server->isRunning() || microtime(true) >= $deadline) {
                        throw new \RuntimeException('The HTTP server did not accept the concurrent request.');
                    }
                    usleep(10000);
                }
            }
            usleep(250000);
            foreach ($clients as $client) {
                $this->assertTrue($client->isRunning(), 'The HTTP request finished before the concurrent lock was released.');
            }
            DB::commit();
            foreach ($clients as $client) {
                $client->wait();
                $this->assertSame(0, $client->getExitCode(), $client->getErrorOutput());
            }

            return array_map(
                fn (Process $client): array => json_decode(substr($client->getOutput(), strlen("READY\n")), true, flags: JSON_THROW_ON_ERROR),
                $clients,
            );
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($clients as $client) {
                if ($client->isRunning()) {
                    $client->stop();
                }
            }
        }
    }

    /**
     * @param  list<Process>  $processes
     * @param  list<Employee>  $employees
     */
    private function runWorkersBehindEmployeeLocks(array $processes, array $employees): void
    {
        $employeeIds = array_map(fn (Employee $employee): string => (string) $employee->getKey(), $employees);
        sort($employeeIds, SORT_STRING);

        DB::beginTransaction();
        try {
            foreach ($employeeIds as $employeeId) {
                Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            }
            foreach ($processes as $process) {
                $process->start();
            }
            $this->waitForWorkers($processes);
            usleep(250000);
            DB::commit();
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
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
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function assertConcurrentAttendanceState(
        array $fixture,
        string $status,
        int $eventCount,
        int $clockInCount,
        int $clockOutCount,
        int $idempotencyKeyCount,
    ): void {
        $records = AttendanceRecord::query()
            ->where('tenant_id', $fixture['tenant']->getKey())
            ->where('employee_id', $fixture['employee']->getKey())
            ->get();
        $this->assertCount(1, $records);
        $this->assertSame($status, $records->first()->status);

        $events = AttendanceEvent::query()
            ->where('attendance_record_id', $records->first()->getKey())
            ->get();
        $this->assertCount($eventCount, $events);
        $this->assertSame(1, $events->where('event_type', 'scheduled')->count());
        $this->assertSame($clockInCount, $events->where('punch_slot', 'clock_in')->count());
        $this->assertSame($clockOutCount, $events->where('punch_slot', 'clock_out')->count());
        $this->assertSame($idempotencyKeyCount, DB::table('attendance_idempotency_keys')
            ->where('tenant_id', $fixture['tenant']->getKey())
            ->where('employee_id', $fixture['employee']->getKey())
            ->count());
    }

    /** @param  array<string, mixed>  $fixture */
    private function assertConcurrentPhotoState(array $fixture, int $count): void
    {
        $tenantId = $fixture['tenant']->getKey();
        $this->assertSame($count, AttendancePhoto::query()->where('tenant_id', $tenantId)->count());
        $this->assertCount($count, Storage::disk('hr-private')->allFiles("attendance/{$tenantId}"));
        $this->assertSame(0, DB::table('attendance_photo_cleanup_intents')->where('tenant_id', $tenantId)->count());
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function removeConcurrencyArtifacts(string $imagePath, array $fixture): void
    {
        if (is_file($imagePath) && ! unlink($imagePath)) {
            throw new \RuntimeException('The temporary concurrency-test image could not be removed.');
        }

        Storage::disk('hr-private')->deleteDirectory("attendance/{$fixture['tenant']->getKey()}");
    }

    /**
     * @param  list<Process>  $processes
     */
    private function waitForWorkers(array $processes): void
    {
        $deadline = microtime(true) + 35;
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

        $this->fail('Concurrent clocking workers did not reach the row-lock barrier.');
    }
}
