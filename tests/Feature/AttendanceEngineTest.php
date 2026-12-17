<?php

namespace Tests\Feature;

use App\Models\AttendanceDefaultConfiguration;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocationSetting;
use App\Models\AttendancePhoto;
use App\Models\AttendancePolicy;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\AttendanceShiftBreak;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Attendance\AdditionalLocationAssignmentService;
use App\Services\Attendance\AttendanceCommandException;
use App\Services\Attendance\AttendanceCommandService;
use App\Services\Attendance\AttendancePhotoRecoveryService;
use App\Services\Attendance\PrivateAttendancePhotoStorage;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Mockery\MockInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AttendanceEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        config(['filesystems.attendance_selfie_host' => gethostname()]);
        Carbon::setTestNow('2026-11-12T02:05:00Z');
        Storage::fake('hr-private');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
        parent::tearDown();
    }

    public function test_additional_location_cannot_be_archived_while_attendance_is_open(): void
    {
        [$owner, $user, $tenant, $employee, $location] = $this->createSchedule();
        $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'location-archive-open')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(UploadedFile::fake()->image('clock.jpg', 10, 10)))
            ->assertCreated();
        app(TenantContext::class)->set($tenant);
        $service = app(AdditionalLocationAssignmentService::class);
        $assignment = $service->create($employee->id, [
            'work_location_id' => $location->id,
            'effective_from' => '2026-11-13',
        ], $owner->id);

        try {
            $service->archive($employee->id, $assignment->id, $owner->id);
            $this->fail('Archiving should be rejected while attendance is open.');
        } catch (AttendanceCommandException $exception) {
            $this->assertSame('OPEN_OCCURRENCE_EXISTS', $exception->errorCode);
            $this->assertSame(409, $exception->statusCode);
        }
        $this->assertNull($assignment->fresh()->archived_at);
        $this->assertSame(0, $employee->changeEvents()->where('event_type', 'attendance_location_archived')->count());
    }

    public function test_owner_report_lists_only_recorded_clock_ins_and_is_tenant_scoped(): void
    {
        [$owner, $user, $tenant, $employee, $location] = $this->createSchedule();
        $id = $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'report-clock-in')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(UploadedFile::fake()->image('clock.jpg', 10, 10)))
            ->assertCreated()->json('data.id');
        $record = AttendanceRecord::query()->findOrFail($id);
        $earlier = $record->replicate();
        $earlier->work_date = '2026-11-11';
        $earlier->save();
        $scheduled = $record->replicate();
        $scheduled->work_date = '2026-11-10';
        $scheduled->status = 'scheduled';
        $scheduled->clocked_in_at = null;
        $scheduled->save();
        [$otherOwner, $otherUser, $otherTenant] = $this->createSchedule();
        $this->asEmployee($otherUser, $otherTenant)->withHeader('Idempotency-Key', 'report-other-tenant')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(UploadedFile::fake()->image('other.jpg', 10, 10)))
            ->assertCreated();

        $url = '/api/v1/attendance/records?from=2026-11-10&to=2026-11-12';
        $hr = User::factory()->create();
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);
        $result = $this->asEmployee($owner, $tenant)->getJson($url)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.employee.id', $employee->id)
            ->assertJsonPath('data.0.work_location.id', $location->id)->assertJsonPath('data.1.id', $earlier->id);
        $this->assertArrayNotHasKey('tenant_id', $result->json('data.0'));
        $this->assertArrayNotHasKey('selfie', $result->json('data.0'));
        $this->assertArrayNotHasKey('location_latitude', $result->json('data.0'));
        $this->assertArrayNotHasKey('rule_snapshot', $result->json('data.0'));
        $this->asEmployee($hr, $tenant)->getJson($url)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $id);
        $this->asEmployee($hr, $otherTenant)->getJson($url)->assertNotFound();
        $unverified = User::factory()->unverified()->create();
        $unverified->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->asEmployee($unverified, $tenant)->getJson($url)->assertForbidden();
        $disabled = User::factory()->create(['account_status' => User::ACCOUNT_STATUS_DISABLED]);
        $disabled->tenants()->attach($tenant->id, ['role' => 'hr']);
        $this->asEmployee($disabled, $tenant)->getJson($url)->assertUnauthorized();
        $this->asEmployee($owner, $tenant)->getJson($url.'&per_page=1&page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $earlier->id);
        $this->asEmployee($owner, $tenant)->getJson($url.'&employee_id='.$employee->id.'&work_location_id='.$location->id.'&status=clocked_in')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->asEmployee($owner, $tenant)->getJson($url.'&status=completed')->assertOk()->assertJsonCount(0, 'data');
        $this->asEmployee($owner, $tenant)->getJson('/api/v1/reports/attendance/daily?date=2026-11-12')
            ->assertOk()->assertJsonPath('data.records', 1)->assertJsonPath('data.clocked_in', 1);
        $this->asEmployee($owner, $tenant)->getJson('/api/v1/reports/attendance/monthly?month=2026-11')
            ->assertOk()->assertJsonPath('data.records', 2)->assertJsonPath('data.completed', 0);
        $this->asEmployee($user, $tenant)->getJson($url)->assertForbidden();
        $this->asEmployee($otherOwner, $otherTenant)->getJson($url.'&employee_id='.$employee->id)->assertOk()->assertJsonCount(0, 'data');
        $employee->delete();
        $this->asEmployee($owner, $tenant)->getJson($url)->assertOk()->assertJsonPath('data.0.employee.id', $employee->id);
        DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->update(['status' => 'revoked']);
        $this->asEmployee($owner, $tenant)->getJson($url)->assertNotFound();
        $hr->tenants()->updateExistingPivot($tenant->id, ['status' => 'revoked']);
        $this->asEmployee($hr, $tenant)->getJson($url)->assertNotFound();
    }

    public function test_clock_in_records_default_configuration_provenance_when_fallback_is_used(): void
    {
        [$owner, $user, $tenant, $employee, $location, $shift] = $this->createSchedule();
        $schedule = AttendanceWorkSchedule::query()->firstOrFail();
        EmployeeAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('employee_id', $employee->id)
            ->update(['work_location_id' => null]);
        EmployeeScheduleAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('employee_id', $employee->id)
            ->delete();
        $configuration = AttendanceDefaultConfiguration::query()->create([
            'tenant_id' => $tenant->id,
            'work_schedule_id' => $schedule->id,
            'work_location_id' => $location->id,
            'effective_from' => '2026-01-01',
            'company_timezone' => 'Asia/Jakarta',
            'created_by_user_id' => $owner->id,
        ]);

        $response = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'default-fallback-clock-in')
            ->post(
                '/api/v1/attendance/me/clock-in',
                $this->commandData(UploadedFile::fake()->image('clock.jpg', 10, 10)),
            )
            ->assertCreated()
            ->assertJsonPath('data.default_configuration_id', $configuration->id)
            ->assertJsonPath('data.work_location.id', $location->id);

        $record = AttendanceRecord::query()->findOrFail($response->json('data.id'));
        $this->assertNull($record->employee_schedule_assignment_id);
        $this->assertSame($configuration->id, $record->attendance_default_configuration_id);
        $this->assertSame($shift->id, $record->shift_id);
    }

    public function test_owner_report_validates_bounded_dates_and_filters(): void
    {
        [$owner, , $tenant] = $this->createSchedule();
        $path = '/api/v1/attendance/records';
        $this->asEmployee($owner, $tenant)->getJson($path)->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->asEmployee($owner, $tenant)->getJson($path.'?from=2026-11-12&to=2026-11-11')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->asEmployee($owner, $tenant)->getJson($path.'?from=2026-01-01&to=2026-04-04')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->asEmployee($owner, $tenant)->getJson($path.'?from=2026-01-01&to=2026-04-03')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asEmployee($owner, $tenant)->getJson($path.'?from=2026-01-01&to=2026-01-02&per_page=101&status=invalid&employee_id=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'status', 'employee_id']);
        $this->asEmployee($owner, $tenant)->getJson($path.'?from=2026-01-01&to=2026-01-02&tenant_id='.$tenant->id)
            ->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
    }

    public function test_fixed_clock_in_and_clock_out_are_private_idempotent_and_use_one_occurrence(): void
    {
        [$owner, $user, $tenant, $employee, $location] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->commandData($photo);

        $first = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-fixed')
            ->post('/api/v1/attendance/me/clock-in', $clockIn);

        $first->assertCreated()
            ->assertJsonPath('data.status', 'clocked_in')
            ->assertJsonPath('data.work_date', '2026-11-12')
            ->assertJsonPath('data.timezone', 'Asia/Jakarta');
        $recordId = $first->json('data.id');
        $this->assertSame(1, AttendanceRecord::query()->count());
        $this->assertSame(2, AttendanceEvent::query()->count());
        $this->assertStringEndsWith('Z', $first->json('data.clocked_in_at'));
        $this->assertDatabaseHas('attendance_events', [
            'attendance_record_id' => $recordId,
            'event_type' => 'clocked_in',
            'punch_slot' => 'clock_in',
        ]);
        $this->assertArrayNotHasKey('tenant_id', $first->json('data'));
        $this->assertArrayNotHasKey('latitude', $first->json('data'));
        $this->assertArrayNotHasKey('storage_path', $first->json('data'));
        $this->assertSame(
            1,
            count(Storage::disk('hr-private')->allFiles("attendance/{$tenant->id}")),
        );
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->asEmployee($user, $tenant)
            ->getJson('/api/v1/attendance/me/today')
            ->assertOk()
            ->assertJsonPath('data.occurrence.id', $recordId)
            ->assertJsonPath('data.can_clock_out', true);
        $this->asEmployee($user, $tenant)
            ->getJson('/api/v1/attendance/me/records')
            ->assertOk()
            ->assertJsonPath('data.0.id', $recordId);
        $downloadUrl = parse_url((string) $first->json('data.selfie.download_url'), PHP_URL_PATH);
        $this->assertIsString($downloadUrl);
        $this->asEmployee($user, $tenant)
            ->get($downloadUrl)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent(
                Storage::disk('hr-private')->get(
                    Storage::disk('hr-private')->allFiles("attendance/{$tenant->id}")[0],
                ),
            );
        $photoId = DB::table('attendance_photos')
            ->where('attendance_event_id', $first->json('data.selfie.event_id'))
            ->value('id');
        $this->assertDatabaseHas('attendance_photo_access_events', [
            'tenant_id' => $tenant->id,
            'attendance_photo_id' => $photoId,
            'actor_user_id' => $user->id,
        ]);

        $retry = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-fixed')
            ->post('/api/v1/attendance/me/clock-in', $clockIn);
        $retry->assertOk()->assertExactJson($first->json());
        $this->assertSame(2, AttendanceEvent::query()->count());
        $changedRequest = $clockIn;
        $changedRequest['latitude'] = -6.20001;
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-fixed')
            ->post('/api/v1/attendance/me/clock-in', $changedRequest)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        $differentKey = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-new-key')
            ->post('/api/v1/attendance/me/clock-in', $clockIn);
        $differentKey->assertStatus(409);
        $this->assertContains($differentKey->json('code'), [
            'OCCURRENCE_ALREADY_EXISTS',
            'OPEN_OCCURRENCE_EXISTS',
        ]);
        $this->assertSame(2, AttendanceEvent::query()->count());

        $event = AttendanceEvent::query()->where('event_type', 'clocked_in')->firstOrFail();
        $event->event_type = 'clocked_out';
        $this->expectException(LogicException::class);
        $event->save();
    }

    public function test_clock_out_completes_the_same_occurrence_and_exact_retries_do_not_duplicate_events(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-complete')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertCreated();
        $recordId = $clockIn->json('data.id');

        Carbon::setTestNow('2026-11-12T10:00:00Z');
        $clockOut = $this->commandData($photo);
        $first = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-out-complete')
            ->post('/api/v1/attendance/me/clock-out', $clockOut);
        $first->assertOk()
            ->assertJsonPath('data.id', $recordId)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.work_date', '2026-11-12')
            ->assertJsonPath('data.worked_minutes', 430)
            ->assertJsonPath('data.unpaid_break_minutes', 45);
        $this->assertSame(1, AttendanceRecord::query()->count());
        $this->assertSame(3, AttendanceEvent::query()->count());

        $retry = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-out-complete')
            ->post('/api/v1/attendance/me/clock-out', $clockOut);
        $retry->assertOk()->assertExactJson($first->json());
        $this->assertSame(3, AttendanceEvent::query()->count());
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-out-new-key')
            ->post('/api/v1/attendance/me/clock-out', $clockOut)
            ->assertStatus(409)
            ->assertJsonPath('code', 'NOT_CLOCKED_IN');
        $this->assertSame(3, AttendanceEvent::query()->count());
    }

    public function test_overnight_clock_out_keeps_the_shift_start_local_work_date(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule(
            timezone: 'UTC',
            startTime: '22:00:00',
            endTime: '06:00:00',
            endsNextDay: true,
            initialTime: '2026-11-12T22:05:00Z',
        );
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-overnight')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertCreated();
        $recordId = $clockIn->json('data.id');

        Carbon::setTestNow('2026-11-13T06:00:00Z');
        $clockOut = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-out-overnight')
            ->post('/api/v1/attendance/me/clock-out', $this->commandData($photo))
            ->assertOk()
            ->assertJsonPath('data.id', $recordId)
            ->assertJsonPath('data.work_date', '2026-11-12')
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame(1, AttendanceRecord::query()->count());
        $record = AttendanceRecord::query()->findOrFail($recordId);
        $this->assertSame('2026-11-12', $record->work_date->toDateString());
        $this->assertSame('completed', $record->status);
    }

    public function test_flexible_shift_uses_its_start_window_required_duration_and_core_hours(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule(
            timezone: 'UTC',
            initialTime: '2026-11-12T09:05:00Z',
            flexible: true,
        );
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-in-flexible')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertCreated()
            ->assertJsonPath('data.arrival_status', 'on_time');

        Carbon::setTestNow('2026-11-12T17:50:00Z');
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'clock-out-flexible')
            ->post('/api/v1/attendance/me/clock-out', $this->commandData($photo))
            ->assertOk()
            ->assertJsonPath('data.id', $clockIn->json('data.id'))
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.worked_minutes', 480)
            ->assertJsonPath('data.core_hours_covered', true);
    }

    public function test_gps_capture_selfie_and_server_owned_fields_are_validated_without_partial_occurrences(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'outside')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo, [
                'latitude' => -6.21,
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OUTSIDE_GEOFENCE');

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'poor-accuracy')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo, [
                'accuracy_meters' => 51,
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'GPS_ACCURACY_TOO_LOW');

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'stale-capture')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo, [
                'captured_at' => '2026-11-12T02:02:59Z',
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STALE_CAPTURE');

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'forged-employee')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo, [
                'employee_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'bad-image')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                UploadedFile::fake()->createWithContent('clock.jpg', 'not an image'),
            ))
            ->assertUnprocessable();

        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertSame(0, AttendanceEvent::query()->count());
        $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_outside_geofence_punches_require_reason_and_are_audited_idempotently(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $withoutReason = $this->commandData($photo, ['latitude' => -6.21]);
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'outside-blank')
            ->post('/api/v1/attendance/me/clock-in', array_merge($withoutReason, ['outside_geofence_reason' => '   ']))
            ->assertUnprocessable()->assertJsonPath('code', 'OUTSIDE_GEOFENCE');
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'outside-long')
            ->post('/api/v1/attendance/me/clock-in', array_merge($withoutReason, ['outside_geofence_reason' => str_repeat('x', 1001)]))
            ->assertUnprocessable()->assertJsonValidationErrors('outside_geofence_reason');
        $this->assertSame(0, AttendanceRecord::query()->count());

        $clockIn = array_merge($withoutReason, ['outside_geofence_reason' => 'Working at client site']);
        $first = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'outside-in')
            ->post('/api/v1/attendance/me/clock-in', $clockIn)
            ->assertCreated()->assertJsonPath('data.location_validation.result', 'outside');
        $event = AttendanceEvent::query()->where('event_type', 'clocked_in')->firstOrFail();
        $this->assertSame('outside', $event->geofence_result);
        $this->assertSame('Working at client site', $event->metadata['outside_geofence_reason']);
        $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'outside-in')
            ->post('/api/v1/attendance/me/clock-in', $clockIn)
            ->assertOk()->assertExactJson($first->json());
        $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'outside-in')
            ->post('/api/v1/attendance/me/clock-in', array_merge($clockIn, ['outside_geofence_reason' => 'Different reason']))
            ->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

        Carbon::setTestNow('2026-11-12T10:00:00Z');
        $clockOut = $this->commandData($photo, ['latitude' => -6.21]);
        $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'outside-out-blank')
            ->post('/api/v1/attendance/me/clock-out', $clockOut)
            ->assertUnprocessable()->assertJsonPath('code', 'OUTSIDE_GEOFENCE');
        $this->asEmployee($user, $tenant)->withHeader('Idempotency-Key', 'outside-out')
            ->post('/api/v1/attendance/me/clock-out', array_merge($clockOut, ['outside_geofence_reason' => 'Still at client site']))
            ->assertOk()->assertJsonPath('data.location_validation.result', 'outside');
        $event = AttendanceEvent::query()->where('event_type', 'clocked_out')->firstOrFail();
        $this->assertSame('Still at client site', $event->metadata['outside_geofence_reason']);
        $this->assertSame(1, AttendanceRecord::query()->count());
        $this->assertSame(3, AttendanceEvent::query()->count());
    }

    public function test_selfie_source_size_must_fit_the_tenant_policy_before_image_reencoding(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        AttendancePolicy::query()->create([
            'tenant_id' => $tenant->id,
            'max_gps_accuracy_meters' => 50,
            'capture_freshness_seconds' => 120,
            'early_clock_in_minutes' => 60,
            'late_clock_in_cutoff_minutes' => 240,
            'missing_clock_out_grace_minutes' => 120,
            'selfie_max_bytes' => 1024,
        ]);
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $source = (string) $photo->getRealPath();
        file_put_contents($source, file_get_contents($source).str_repeat('x', 2048));

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'selfie-policy-size')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'INVALID_SELFIE');

        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_database_failures_roll_back_clock_in_and_remove_stored_photo_before_retry(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $data = $this->commandData($photo);
        $this->withoutExceptionHandling();

        foreach ([AttendanceRecord::class, AttendanceEvent::class, AttendancePhoto::class] as $model) {
            $event = 'eloquent.creating: '.$model;
            Event::listen($event, function () use ($model): void {
                if ($model === AttendancePhoto::class) {
                    $this->assertCount(1, Storage::disk('hr-private')->allFiles('attendance'));
                }

                throw new RuntimeException('Simulated attendance database failure');
            });

            try {
                $this->asEmployee($user, $tenant)
                    ->withHeader('Idempotency-Key', 'database-failure-retry')
                    ->post('/api/v1/attendance/me/clock-in', $data);
                $this->fail('The simulated database failure was not raised.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated attendance database failure', $exception->getMessage());
            } finally {
                Event::forget($event);
            }

            $this->assertDatabaseCount('attendance_records', 0);
            $this->assertDatabaseCount('attendance_events', 0);
            $this->assertDatabaseCount('attendance_photos', 0);
            $this->assertDatabaseCount('attendance_idempotency_keys', 0);
            $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
        }

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'database-failure-retry')
            ->post('/api/v1/attendance/me/clock-in', $data)
            ->assertCreated();
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseCount('attendance_photos', 1);
        $this->assertCount(1, Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_storage_failure_rolls_back_clock_in_and_allows_retry(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $data = $this->commandData($photo);
        $this->partialMock(PrivateAttendancePhotoStorage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('store')
                ->once()
                ->andThrow(new RuntimeException('Simulated private storage failure'));
        });
        $this->withoutExceptionHandling();

        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'storage-failure-retry')
                ->post('/api/v1/attendance/me/clock-in', $data);
            $this->fail('The simulated storage failure was not raised.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated private storage failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->assertDatabaseCount('attendance_photos', 0);
        $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));

        $this->app->forgetInstance(PrivateAttendancePhotoStorage::class);
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'storage-failure-retry')
            ->post('/api/v1/attendance/me/clock-in', $data)
            ->assertCreated();
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseCount('attendance_photos', 1);
        $this->assertCount(1, Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_partial_file_write_is_removed_using_its_preexisting_intent(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $this->partialMock(PrivateAttendancePhotoStorage::class, function (MockInterface $mock) use ($tenant): void {
            $mock->shouldReceive('store')->once()->andReturnUsing(function (array $photo, string $path) use ($tenant): void {
                $this->assertDatabaseHas('attendance_photo_cleanup_intents', [
                    'tenant_id' => $tenant->id,
                    'storage_path' => $path,
                ]);
                Storage::disk('hr-private')->put($path, 'partially written');
                throw new RuntimeException('Simulated partial write failure');
            });
        });
        $this->withoutExceptionHandling();
        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'partial-write')
                ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                    UploadedFile::fake()->image('clock.jpg', 10, 10),
                ));
            $this->fail('The simulated partial write should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated partial write failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
        $this->assertDatabaseCount('attendance_photos', 0);
        $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_failed_photo_cleanup_is_reported_and_transaction_is_rolled_back(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $this->partialMock(PrivateAttendancePhotoStorage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('delete')
                ->once()
                ->andThrow(new RuntimeException('Simulated photo cleanup failure'));
        });
        $event = 'eloquent.creating: '.AttendancePhoto::class;
        Event::listen($event, static function (): void {
            throw new RuntimeException('Simulated photo metadata failure');
        });
        $this->withoutExceptionHandling();
        Log::spy();

        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'cleanup-failure')
                ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                    UploadedFile::fake()->image('clock.jpg', 10, 10),
                ));
            $this->fail('The simulated cleanup failure was not raised.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('private image could not be reconciled', $exception->getMessage());
            $this->assertSame('Simulated photo metadata failure', $exception->getPrevious()?->getMessage());
        } finally {
            Event::forget($event);
        }

        Log::shouldHaveReceived('error')->once();
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->assertDatabaseCount('attendance_photos', 0);
        $this->assertCount(1, Storage::disk('hr-private')->allFiles('attendance'));
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 1);
        $this->assertDatabaseHas('attendance_photo_cleanup_intents', ['failed_attempts' => 1]);

        $this->app->forgetInstance(PrivateAttendancePhotoStorage::class);
        $this->artisan('attendance-photos:recover')->assertExitCode(0);
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
        $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
    }

    public function test_recovery_skips_an_active_writer_then_cleans_its_crash_intent(): void
    {
        [, , $tenant] = $this->createSchedule();
        $recovery = app(AttendancePhotoRecoveryService::class);
        $path = "attendance/{$tenant->id}/".Str::uuid().'.jpg';

        $recovery->withLock(function () use ($recovery, $tenant, $path): void {
            $id = $recovery->createIntent((string) $tenant->id, $path);
            Storage::disk('hr-private')->put($path, 'incomplete private file');
            DB::beginTransaction();
            try {
                $recovery->lockIntent((string) $tenant->id, $id);
                $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.hr-private.root' => getenv('SELFIE_TEST_ROOT')]);
$result = $app->make(App\Services\Attendance\AttendancePhotoRecoveryService::class)->recover(10);
echo $result['busy'] ? 'busy' : 'not-busy';
PHP;
                $worker = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_ENV' => 'testing',
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => ':memory:',
                    'DB_URL' => '',
                    'ATTENDANCE_SELFIE_HOST' => gethostname(),
                    'SELFIE_TEST_ROOT' => Storage::disk('hr-private')->path(''),
                ], timeout: 15);
                $worker->mustRun();
                $this->assertSame('busy', $worker->getOutput());
                Storage::disk('hr-private')->assertExists($path);
                $this->assertDatabaseHas('attendance_photo_cleanup_intents', ['id' => $id]);
            } finally {
                DB::rollBack();
            }
        });

        $this->artisan('attendance-photos:recover')->assertExitCode(0);
        Storage::disk('hr-private')->assertMissing($path);
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
    }

    public function test_recovery_failure_remains_pending_and_is_retried(): void
    {
        [, , $tenant] = $this->createSchedule();
        $recovery = app(AttendancePhotoRecoveryService::class);
        $path = "attendance/{$tenant->id}/".Str::uuid().'.jpg';
        $id = $recovery->withLock(function () use ($recovery, $tenant, $path): string {
            $id = $recovery->createIntent((string) $tenant->id, $path);
            Storage::disk('hr-private')->put($path, 'orphan');

            return $id;
        });
        $this->partialMock(PrivateAttendancePhotoStorage::class, function (MockInterface $mock): void {
            $mock->shouldReceive('delete')->once()->andThrow(new RuntimeException('Simulated deletion failure'));
        });
        Log::spy();

        $this->artisan('attendance-photos:recover')->assertExitCode(1);
        Log::shouldHaveReceived('error')->once();
        Storage::disk('hr-private')->assertExists($path);
        $this->assertDatabaseHas('attendance_photo_cleanup_intents', ['id' => $id, 'failed_attempts' => 1]);

        $this->app->forgetInstance(PrivateAttendancePhotoStorage::class);
        $this->artisan('attendance-photos:recover')->assertExitCode(0);
        Storage::disk('hr-private')->assertMissing($path);
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
    }

    public function test_a_writer_process_exit_during_a_transaction_leaves_a_recoverable_intent(): void
    {
        $database = storage_path('framework/testing/attendance-recovery-'.Str::uuid().'.sqlite');
        $file = fopen($database, 'x');
        if ($file === false) {
            throw new RuntimeException('Unable to create the isolated recovery test database.');
        }
        fclose($file);
        $originalDefault = config('database.default');
        $originalSqliteDatabase = config('database.connections.sqlite.database');

        try {
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database]);
            DB::purge('sqlite');
            $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
            $tenant = Tenant::factory()->create();
            $path = "attendance/{$tenant->id}/".Str::uuid().'.jpg';
            $script = <<<'PHP'
require getcwd().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
$app = require getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.hr-private.root' => getenv('SELFIE_TEST_ROOT')]);
$recovery = $app->make(App\Services\Attendance\AttendancePhotoRecoveryService::class);
$recovery->withLock(function () use ($recovery): void {
    $tenant = getenv('SELFIE_TEST_TENANT');
    $path = getenv('SELFIE_TEST_PATH');
    $id = $recovery->createIntent($tenant, $path);
    Illuminate\Support\Facades\DB::beginTransaction();
    $recovery->lockIntent($tenant, $id);
    Illuminate\Support\Facades\Storage::disk('hr-private')->put($path, 'orphan');
    exit(17);
});
PHP;
            $writer = new Process([PHP_BINARY, '-r', $script], base_path(), [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database,
                'DB_URL' => '',
                'ATTENDANCE_SELFIE_HOST' => gethostname(),
                'SELFIE_TEST_ROOT' => Storage::disk('hr-private')->path(''),
                'SELFIE_TEST_TENANT' => (string) $tenant->id,
                'SELFIE_TEST_PATH' => $path,
            ], timeout: 15);
            $writer->run();
            $this->assertSame(17, $writer->getExitCode(), $writer->getErrorOutput());
            $this->assertDatabaseHas('attendance_photo_cleanup_intents', [
                'tenant_id' => $tenant->id,
                'storage_path' => $path,
            ]);
            Storage::disk('hr-private')->assertExists($path);

            $this->artisan('attendance-photos:recover')->assertExitCode(0);
            Storage::disk('hr-private')->assertMissing($path);
            $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
        } finally {
            DB::purge('sqlite');
            config([
                'database.default' => $originalDefault,
                'database.connections.sqlite.database' => $originalSqliteDatabase,
            ]);
            foreach ([$database, $database.'-journal', $database.'-wal', $database.'-shm'] as $path) {
                if (is_file($path) && ! unlink($path)) {
                    throw new RuntimeException('Unable to remove the isolated recovery test database.');
                }
            }
        }
    }

    public function test_recovery_preserves_a_photo_with_committed_metadata(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'committed-photo')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                UploadedFile::fake()->image('clock.jpg', 10, 10),
            ))->assertCreated();
        $path = AttendancePhoto::query()->value('storage_path');
        DB::table('attendance_photo_cleanup_intents')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'storage_path' => $path,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('attendance-photos:recover')->assertExitCode(0);
        Storage::disk('hr-private')->assertExists($path);
        $this->assertDatabaseCount('attendance_photos', 1);
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
    }

    public function test_a_generated_path_collision_never_overwrites_or_deletes_an_existing_photo(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'collision-original')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                UploadedFile::fake()->image('clock.jpg', 10, 10),
            ))->assertCreated();
        $path = AttendancePhoto::query()->value('storage_path');
        $contents = Storage::disk('hr-private')->get($path);
        $this->partialMock(PrivateAttendancePhotoStorage::class, function (MockInterface $mock) use ($path): void {
            $mock->shouldReceive('newPath')->once()->andReturn($path);
        });
        $this->withoutExceptionHandling();
        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'collision-new')
                ->post('/api/v1/attendance/me/clock-out', $this->commandData(
                    UploadedFile::fake()->image('clock.jpg', 10, 10),
                ));
            $this->fail('A colliding path should fail closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already reserved', $exception->getMessage());
        }
        $this->assertSame($contents, Storage::disk('hr-private')->get($path));
        $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
    }

    public function test_clocking_rejects_an_outer_transaction_before_creating_a_cleanup_intent(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $this->withoutExceptionHandling();
        DB::beginTransaction();
        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'nested-transaction')
                ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                    UploadedFile::fake()->image('clock.jpg', 10, 10),
                ));
            $this->fail('The outer transaction should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('existing database transaction', $exception->getMessage());
            $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
            $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_unconfigured_or_wrong_host_fails_closed(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        config(['filesystems.attendance_selfie_host' => 'another-host']);
        $this->withoutExceptionHandling();
        try {
            $this->asEmployee($user, $tenant)
                ->withHeader('Idempotency-Key', 'wrong-selfie-host')
                ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                    UploadedFile::fake()->image('clock.jpg', 10, 10),
                ));
            $this->fail('The unapproved host should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('configured single host', $exception->getMessage());
            $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
            $this->assertSame([], Storage::disk('hr-private')->allFiles('attendance'));
        }
    }

    public function test_clocking_rejects_a_raw_pdo_outer_transaction(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        try {
            app(AttendanceCommandService::class)->clockIn(
                $user,
                $tenant,
                [],
                UploadedFile::fake()->image('clock.jpg', 10, 10),
                'raw-transaction',
            );
            $this->fail('The raw transaction should have been rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('existing database transaction', $exception->getMessage());
            $this->assertDatabaseCount('attendance_photo_cleanup_intents', 0);
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_cleanup_intents_prevent_migration_rollback(): void
    {
        [, , $tenant] = $this->createSchedule();
        $recovery = app(AttendancePhotoRecoveryService::class);
        $path = "attendance/{$tenant->id}/".Str::uuid().'.jpg';
        $id = $recovery->withLock(fn () => $recovery->createIntent((string) $tenant->id, $path));
        $migration = require database_path('migrations/2026_11_12_215313_create_attendance_photo_cleanup_intents_table.php');

        try {
            $migration->down();
            $this->fail('Rollback should reject pending cleanup intents.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('cleanup intents exist', $exception->getMessage());
            $this->assertDatabaseCount('attendance_photo_cleanup_intents', 1);
        }
        DB::table('attendance_photo_cleanup_intents')->where('id', $id)->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('attendance_photo_cleanup_intents'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('attendance_photo_cleanup_intents'));
    }

    public function test_cleanup_intent_requires_an_existing_tenant(): void
    {
        $this->expectException(QueryException::class);
        DB::table('attendance_photo_cleanup_intents')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => (string) Str::uuid(),
            'storage_path' => 'attendance/'.Str::uuid().'/'.Str::uuid().'.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_missing_private_photo_fails_without_recording_access(): void
    {
        [, $user, $tenant] = $this->createSchedule();
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'missing-photo')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData(
                UploadedFile::fake()->image('clock.jpg', 10, 10),
            ))
            ->assertCreated();
        $path = Storage::disk('hr-private')->allFiles('attendance')[0];
        Storage::disk('hr-private')->delete($path);

        $this->asEmployee($user, $tenant)
            ->get((string) parse_url($clockIn->json('data.selfie.download_url'), PHP_URL_PATH))
            ->assertInternalServerError();
        $this->assertDatabaseCount('attendance_photo_access_events', 0);
    }

    public function test_owner_and_revoked_employee_membership_cannot_use_clocking_routes(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);

        $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->withHeader('Idempotency-Key', 'owner-clock')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertForbidden();

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->update(['status' => 'revoked']);

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'revoked-clock')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertNotFound();

        $this->assertSame(0, AttendanceRecord::query()->count());
    }

    public function test_attendance_selfies_are_private_to_the_owner_and_subject_employee(): void
    {
        [$owner, $user, $tenant, $employee] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'private-photo')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertCreated();
        $recordId = $clockIn->json('data.id');
        $eventId = $clockIn->json('data.selfie.event_id');
        $photoPath = Storage::disk('hr-private')->allFiles("attendance/{$tenant->id}")[0];
        $photoContents = Storage::disk('hr-private')->get($photoPath);
        $downloadPath = "/api/v1/attendance/records/{$recordId}/events/{$eventId}/photo";

        $this->asEmployee($user, $tenant)
            ->get($downloadPath)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertStreamedContent($photoContents);

        $otherUser = User::factory()->create(['email_verified_at' => now()]);
        $otherUser->tenants()->attach($tenant->id, ['role' => 'employee']);
        $otherEmployee = Employee::factory()->forTenant($tenant)->create();
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $otherEmployee->id,
            'user_id' => $otherUser->id,
            'effective_from' => '2026-01-01',
            'created_by_user_id' => $owner->id,
        ]);

        $this->asEmployee($otherUser, $tenant)
            ->get($downloadPath)
            ->assertForbidden();

        $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->get($downloadPath)
            ->assertOk()
            ->assertStreamedContent($photoContents);

        $this->assertDatabaseCount('attendance_photo_access_events', 2);
        $this->assertSame('active', $employee->fresh()->status);
    }

    public function test_inactive_employee_cannot_create_a_new_occurrence(): void
    {
        [$owner, $user, $tenant, $employee] = $this->createSchedule();
        $employee->update(['status' => 'inactive']);
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'inactive-clock')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertForbidden()
            ->assertJsonPath('code', 'EMPLOYEE_NOT_ACTIVE');

        $this->assertSame(0, AttendanceRecord::query()->count());
    }

    public function test_clock_in_without_an_effective_working_shift_does_not_create_an_occurrence(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        AttendanceWorkSchedule::query()->firstOrFail()->update(['is_active' => false]);
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);

        $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'inactive-schedule')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'NOT_SCHEDULED');

        $this->assertSame(0, AttendanceRecord::query()->count());
        $this->assertSame(0, AttendanceEvent::query()->count());
    }

    public function test_revoked_employee_link_cannot_read_attendance_history_or_private_photo(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();
        $photo = UploadedFile::fake()->image('clock.jpg', 10, 10);
        $clockIn = $this->asEmployee($user, $tenant)
            ->withHeader('Idempotency-Key', 'link-revoked-photo')
            ->post('/api/v1/attendance/me/clock-in', $this->commandData($photo))
            ->assertCreated();
        $recordId = $clockIn->json('data.id');
        $eventId = $clockIn->json('data.selfie.event_id');
        DB::table('employee_user_links')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->update([
                'effective_to' => '2026-11-11',
                'revoked_at' => now(),
            ]);

        $this->asEmployee($user, $tenant)
            ->getJson('/api/v1/attendance/me/records')
            ->assertForbidden();
        $this->asEmployee($user, $tenant)
            ->get("/api/v1/attendance/records/{$recordId}/events/{$eventId}/photo")
            ->assertForbidden();
        $this->assertDatabaseCount('attendance_photo_access_events', 0);

        $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->get("/api/v1/attendance/records/{$recordId}/events/{$eventId}/photo")
            ->assertOk();
        $this->assertDatabaseCount('attendance_photo_access_events', 1);
    }

    public function test_owner_policy_configuration_is_bounded_and_audited(): void
    {
        [$owner, $user, $tenant] = $this->createSchedule();

        $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->getJson('/api/v1/attendance/settings')
            ->assertOk()
            ->assertJsonPath('data.max_gps_accuracy_meters', 50)
            ->assertJsonPath('data.capture_freshness_seconds', 120)
            ->assertJsonMissingPath('data.tenant_id');

        $updated = $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->putJson('/api/v1/attendance/settings', [
                'max_gps_accuracy_meters' => 75,
                'capture_freshness_seconds' => 120,
                'early_clock_in_minutes' => 60,
                'late_clock_in_cutoff_minutes' => 240,
                'missing_clock_out_grace_minutes' => 120,
                'selfie_max_bytes' => 5242880,
            ]);
        $updated->assertOk()->assertJsonPath('data.max_gps_accuracy_meters', 75);
        $this->assertDatabaseHas('attendance_configuration_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $owner->id,
            'subject_type' => 'attendance_policy',
            'event_type' => 'updated',
        ]);

        $this->actingAs($owner)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->putJson('/api/v1/attendance/settings', [
                'max_gps_accuracy_meters' => 10001,
                'capture_freshness_seconds' => 120,
                'early_clock_in_minutes' => 60,
                'late_clock_in_cutoff_minutes' => 240,
                'missing_clock_out_grace_minutes' => 120,
                'selfie_max_bytes' => 5242880,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('max_gps_accuracy_meters');
    }

    private function createSchedule(
        string $timezone = 'Asia/Jakarta',
        string $startTime = '09:00:00',
        string $endTime = '17:00:00',
        bool $endsNextDay = false,
        string $initialTime = '2026-11-12T02:05:00Z',
        bool $flexible = false,
    ): array {
        Carbon::setTestNow($initialTime);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $tenant = Tenant::factory()->create();
        $owner->tenants()->attach($tenant->id, ['role' => 'owner']);
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);

        $employee = Employee::factory()->forTenant($tenant)->create([
            'join_date' => '2026-01-01',
            'status' => 'active',
        ]);
        EmployeeUserLink::query()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'effective_from' => '2026-01-01',
            'created_by_user_id' => $owner->id,
        ]);

        $location = WorkLocation::factory()->forTenant($tenant)->create([
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'geofence_radius_meters' => 250,
            'is_active' => true,
        ]);
        AttendanceLocationSetting::query()->create([
            'tenant_id' => $tenant->id,
            'work_location_id' => $location->id,
            'timezone' => $timezone,
        ]);
        EmployeeAssignment::factory()->forEmployee($employee)->create([
            'work_location_id' => $location->id,
            'effective_from' => '2026-01-01',
        ]);

        $shift = AttendanceShift::factory()->forTenant($tenant)->create($flexible ? [
            'kind' => AttendanceShift::KIND_FLEXIBLE,
            'start_time' => null,
            'end_time' => null,
            'ends_next_day' => null,
            'earliest_start_time' => '08:00:00',
            'latest_start_time' => '10:00:00',
            'core_start_time' => '10:00:00',
            'core_end_time' => '16:00:00',
            'required_work_minutes' => 480,
        ] : [
            'start_time' => $startTime,
            'end_time' => $endTime,
            'ends_next_day' => $endsNextDay,
        ]);
        AttendanceShiftBreak::query()->create([
            'tenant_id' => $tenant->id,
            'shift_id' => $shift->id,
            'start_offset_minutes' => 240,
            'end_offset_minutes' => 285,
            'is_paid' => false,
            'sort_order' => 1,
        ]);
        $schedule = AttendanceWorkSchedule::factory()->forTenant($tenant)->create();
        $this->insertScheduleDays($tenant, $schedule, $shift, 4);
        EmployeeScheduleAssignment::factory()->create([
            'tenant_id' => $tenant->id,
            'employee_id' => $employee->id,
            'work_schedule_id' => $schedule->id,
            'effective_from' => '2026-01-01',
        ]);

        return [$owner, $user, $tenant, $employee, $location, $shift];
    }

    private function asEmployee(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user)
            ->withHeader('X-Tenant-ID', $tenant->id)
            ->withHeader('Accept', 'application/json');
    }

    /**
     * @return array<string, mixed>
     */
    private function commandData(UploadedFile $photo, array $overrides = []): array
    {
        return array_replace([
            'latitude' => -6.2,
            'longitude' => 106.8167,
            'accuracy_meters' => 10,
            'captured_at' => Carbon::now('UTC')->subSeconds(2)->toIso8601String(),
            'selfie' => $photo,
        ], $overrides);
    }

    private function insertScheduleDays(
        Tenant $tenant,
        AttendanceWorkSchedule $schedule,
        AttendanceShift $shift,
        int $workingDay,
    ): void {
        $now = now();
        for ($day = 1; $day <= 7; $day++) {
            DB::table('attendance_work_schedule_days')->insert([
                'tenant_id' => $tenant->id,
                'work_schedule_id' => $schedule->id,
                'day_of_week' => $day,
                'is_working_day' => $day === $workingDay,
                'shift_id' => $day === $workingDay ? $shift->id : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
