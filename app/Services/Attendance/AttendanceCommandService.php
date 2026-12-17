<?php

namespace App\Services\Attendance;

use App\Http\Resources\Api\V1\AttendanceRecordResource;
use App\Models\AttendanceEvent;
use App\Models\AttendanceIdempotencyKey;
use App\Models\AttendancePhoto;
use App\Models\AttendancePolicy;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Authentication\EmployeeUserLinkService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AttendanceCommandService
{
    public function __construct(
        private readonly EmployeeUserLinkService $employeeUserLinks,
        private readonly ScheduleResolutionService $scheduleResolution,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly AttendancePolicyService $policies,
        private readonly AttendanceGeofenceValidator $geofence,
        private readonly PrivateAttendancePhotoStorage $photos,
        private readonly AttendancePhotoRecoveryService $photoRecovery,
        private readonly AttendanceCalculationService $calculations,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function clockIn(
        User $authenticatedUser,
        Tenant $tenant,
        array $input,
        UploadedFile $selfie,
        string $idempotencyKey,
    ): array {
        $this->photoRecovery->assertNoTransaction();
        $preparedPhoto = $this->photos->prepare($selfie, 5242880);
        $capturedAt = $this->parseCapturedAt((string) $input['captured_at']);
        $now = Carbon::now('UTC')->toDateTimeImmutable();
        $fingerprint = $this->fingerprint('clock_in', $input, $capturedAt, $preparedPhoto);
        $this->validateIdempotencyKey($idempotencyKey);

        return $this->withPhotoIntent($tenant, $preparedPhoto, function (string $path, string $intentId) use (
            $authenticatedUser, $tenant, $input, $idempotencyKey, $fingerprint, $preparedPhoto, $capturedAt, $now,
        ): array {
            return DB::transaction(function () use (
                $authenticatedUser,
                $tenant,
                $input,
                $idempotencyKey,
                $fingerprint,
                $preparedPhoto,
                $capturedAt,
                $now,
                $path,
                $intentId,
            ): array {
                $this->photoRecovery->lockIntent((string) $tenant->getKey(), $intentId);

                [$user, $employee, $membership, $link] = $this->lockPrincipal(
                    $authenticatedUser,
                    $tenant,
                    false,
                );

                $retry = $this->findIdempotentResult(
                    $tenant,
                    $employee,
                    $idempotencyKey,
                    'clock_in',
                    $fingerprint,
                );
                if ($retry !== null) {
                    return $retry;
                }

                $resolution = $this->resolveClockInSchedule($user, $tenant, $now);
                if ($resolution === null || ! $resolution['eligible']) {
                    throw new AttendanceCommandException(
                        'NOT_SCHEDULED',
                        422,
                        'No eligible work schedule was found for this time.',
                    );
                }

                $workDate = (string) $resolution['work_date'];
                $this->assertLinkEffective($link, $workDate);
                if (Carbon::parse($employee->join_date)->toDateString() > $workDate) {
                    throw new AttendanceCommandException(
                        'EMPLOYEE_NOT_ACTIVE',
                        403,
                        'The employee is not eligible for attendance on this work date.',
                    );
                }

                $policy = $this->policies->forTenant($tenant);
                $this->assertPhotoWithinPolicy($preparedPhoto, $policy);
                $this->assertCaptureFreshness($capturedAt, $now, $policy);
                $location = $resolution['work_location'];
                if (! $location instanceof WorkLocation) {
                    throw new AttendanceCommandException(
                        'LOCATION_NOT_CONFIGURED',
                        422,
                        'The scheduled work location is not configured for attendance.',
                    );
                }

                $gps = $this->geofence->validate(
                    $location,
                    $policy,
                    (float) $input['latitude'],
                    (float) $input['longitude'],
                    (float) $input['accuracy_meters'],
                    $input['outside_geofence_reason'] ?? null,
                );
                $this->assertClockInWindow($resolution, $policy, $now);

                $record = AttendanceRecord::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->where('employee_id', $employee->getKey())
                    ->where('work_date', $workDate)
                    ->lockForUpdate()
                    ->first();

                if ($record !== null) {
                    throw new AttendanceCommandException(
                        'OCCURRENCE_ALREADY_EXISTS',
                        409,
                        'An attendance occurrence already exists for this work date.',
                    );
                }
                $openRecord = AttendanceRecord::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->where('employee_id', $employee->getKey())
                    ->where('status', 'clocked_in')
                    ->first();
                if ($openRecord !== null) {
                    throw new AttendanceCommandException(
                        'OPEN_OCCURRENCE_EXISTS',
                        409,
                        'An open attendance occurrence must be completed before another clock-in.',
                    );
                }

                $shift = $resolution['shift'];
                if (! $shift instanceof AttendanceShift) {
                    throw new AttendanceCommandException(
                        'NOT_SCHEDULED',
                        422,
                        'The scheduled shift is not available.',
                    );
                }

                $breaks = $shift->breaks
                    ->map(fn ($break): array => [
                        'start_offset_minutes' => (int) $break->start_offset_minutes,
                        'end_offset_minutes' => (int) $break->end_offset_minutes,
                        'is_paid' => (bool) $break->is_paid,
                    ])
                    ->all();
                $policySnapshot = $this->policySnapshot($policy);
                $record = AttendanceRecord::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'employee_id' => $employee->getKey(),
                    'work_date' => $workDate,
                    'schedule_day_of_week' => $resolution['day_of_week'],
                    'status' => 'scheduled',
                    'employee_assignment_id' => $resolution['employee_assignment']->getKey(),
                    'employee_schedule_assignment_id' => $resolution['schedule_assignment']?->getKey(),
                    'attendance_default_configuration_id' => $resolution['default_configuration']?->getKey(),
                    'work_schedule_id' => $resolution['work_schedule']->getKey(),
                    'shift_id' => $shift->getKey(),
                    'work_location_id' => $location->getKey(),
                    'timezone' => $resolution['timezone'],
                    'location_latitude' => $location->latitude,
                    'location_longitude' => $location->longitude,
                    'geofence_radius_meters' => $location->geofence_radius_meters,
                    'shift_kind' => $shift->kind,
                    'scheduled_start_at' => $resolution['scheduled_start_at'],
                    'scheduled_end_at' => $resolution['scheduled_end_at'],
                    'rule_snapshot' => $this->calculations->snapshot(
                        $shift,
                        $breaks,
                        $policySnapshot,
                    ),
                ]);
                AttendanceEvent::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'attendance_record_id' => $record->getKey(),
                    'event_type' => 'scheduled',
                    'punch_slot' => null,
                    'actor_user_id' => null,
                    'occurred_at' => $this->databaseTime($now),
                ]);

                $arrival = $this->calculations->arrival(
                    $shift,
                    $workDate,
                    (string) $resolution['timezone'],
                    $resolution['scheduled_start_at'],
                    $now,
                );
                $record->forceFill([
                    'status' => 'clocked_in',
                    'clocked_in_at' => $this->databaseTime($now),
                    'arrival_status' => $arrival['status'],
                    'late_minutes' => $arrival['late_minutes'],
                ])->save();

                $event = AttendanceEvent::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'attendance_record_id' => $record->getKey(),
                    'event_type' => 'clocked_in',
                    'punch_slot' => 'clock_in',
                    'actor_user_id' => $user->getKey(),
                    'occurred_at' => $this->databaseTime($now),
                    'captured_at' => $this->databaseTime($capturedAt),
                    'latitude' => $input['latitude'],
                    'longitude' => $input['longitude'],
                    'accuracy_meters' => $input['accuracy_meters'],
                    'distance_meters' => $gps['distance_meters'],
                    'geofence_result' => $gps['result'],
                    'metadata' => [
                        'device_id_present' => isset($input['device_id']),
                        'is_mock_location' => filter_var($input['is_mock_location'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        ...($gps['result'] === 'outside'
                            ? ['outside_geofence_reason' => trim($input['outside_geofence_reason'])]
                            : []),
                    ],
                ]);

                $this->photos->store($preparedPhoto, $path);
                $this->createPhoto($tenant, $event, $path, $preparedPhoto, $now);
                $record->load(['shift', 'workLocation', 'events.photo']);
                $body = $this->recordBody($record);
                $this->storeIdempotencyResult(
                    $tenant,
                    $employee,
                    $idempotencyKey,
                    'clock_in',
                    $fingerprint,
                    $record,
                    201,
                    $body,
                );

                return ['status' => 201, 'body' => $body];
            }, 3);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function clockOut(
        User $authenticatedUser,
        Tenant $tenant,
        array $input,
        UploadedFile $selfie,
        string $idempotencyKey,
    ): array {
        $this->photoRecovery->assertNoTransaction();
        $preparedPhoto = $this->photos->prepare($selfie, 5242880);
        $capturedAt = $this->parseCapturedAt((string) $input['captured_at']);
        $now = Carbon::now('UTC')->toDateTimeImmutable();
        $fingerprint = $this->fingerprint('clock_out', $input, $capturedAt, $preparedPhoto);
        $this->validateIdempotencyKey($idempotencyKey);

        return $this->withPhotoIntent($tenant, $preparedPhoto, function (string $path, string $intentId) use (
            $authenticatedUser, $tenant, $input, $idempotencyKey, $fingerprint, $preparedPhoto, $capturedAt, $now,
        ): array {
            return DB::transaction(function () use (
                $authenticatedUser,
                $tenant,
                $input,
                $idempotencyKey,
                $fingerprint,
                $preparedPhoto,
                $capturedAt,
                $now,
                $path,
                $intentId,
            ): array {
                $this->photoRecovery->lockIntent((string) $tenant->getKey(), $intentId);

                [$user, $employee, , $link] = $this->lockPrincipal(
                    $authenticatedUser,
                    $tenant,
                    true,
                );
                $retry = $this->findIdempotentResult(
                    $tenant,
                    $employee,
                    $idempotencyKey,
                    'clock_out',
                    $fingerprint,
                );
                if ($retry !== null) {
                    return $retry;
                }

                $records = AttendanceRecord::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->where('employee_id', $employee->getKey())
                    ->where('status', 'clocked_in')
                    ->with(['shift', 'workLocation', 'events.photo'])
                    ->lockForUpdate()
                    ->get();
                if ($records->count() !== 1) {
                    throw new AttendanceCommandException(
                        $records->isEmpty() ? 'NOT_CLOCKED_IN' : 'AMBIGUOUS_OPEN_OCCURRENCE',
                        409,
                        'There is no single open attendance occurrence to clock out.',
                    );
                }

                $record = $records->first();
                $this->assertLinkEffective($link, $record->work_date->toDateString());
                $snapshot = $record->rule_snapshot;
                $policy = $this->policyFromSnapshot($snapshot['policy']);
                $this->assertPhotoWithinPolicy($preparedPhoto, $policy);
                $this->assertCaptureFreshness($capturedAt, $now, $policy);
                $location = $this->snapshotLocation($record, $record->workLocation);
                $gps = $this->geofence->validate(
                    $location,
                    $policy,
                    (float) $input['latitude'],
                    (float) $input['longitude'],
                    (float) $input['accuracy_meters'],
                    $input['outside_geofence_reason'] ?? null,
                );

                $shift = $this->shiftFromSnapshot($snapshot['shift']);
                $breaks = $snapshot['breaks'];
                $clockedInAt = $record->clocked_in_at->toDateTimeImmutable();
                $scheduledStart = $record->scheduled_start_at?->toDateTimeImmutable();
                $scheduledEnd = $record->scheduled_end_at?->toDateTimeImmutable();
                $departure = $this->calculations->departure(
                    $shift,
                    $scheduledEnd,
                    $scheduledStart,
                    $clockedInAt,
                    $now,
                    $breaks,
                    $record->shift_kind,
                    $record->work_date->toDateString(),
                    $record->timezone,
                    $policy->missing_clock_out_grace_minutes,
                );
                if ($now->getTimestamp() > $departure['closure_at']->getTimestamp()) {
                    throw new AttendanceCommandException(
                        'ATTENDANCE_WINDOW_CLOSED',
                        409,
                        'The attendance occurrence is closed for clocking.',
                    );
                }

                $record->forceFill([
                    'status' => 'completed',
                    'clocked_out_at' => $this->databaseTime($now),
                    'departure_status' => $departure['status'],
                    'core_hours_covered' => $departure['core_hours_covered'],
                    'early_departure_minutes' => $departure['early_departure_minutes'],
                    'worked_minutes' => $departure['worked_minutes'],
                    'unpaid_break_minutes' => $departure['unpaid_break_minutes'],
                ])->save();
                $event = AttendanceEvent::query()->create([
                    'tenant_id' => $tenant->getKey(),
                    'attendance_record_id' => $record->getKey(),
                    'event_type' => 'clocked_out',
                    'punch_slot' => 'clock_out',
                    'actor_user_id' => $user->getKey(),
                    'occurred_at' => $this->databaseTime($now),
                    'captured_at' => $this->databaseTime($capturedAt),
                    'latitude' => $input['latitude'],
                    'longitude' => $input['longitude'],
                    'accuracy_meters' => $input['accuracy_meters'],
                    'distance_meters' => $gps['distance_meters'],
                    'geofence_result' => $gps['result'],
                    'metadata' => [
                        'device_id_present' => isset($input['device_id']),
                        'is_mock_location' => filter_var($input['is_mock_location'] ?? false, FILTER_VALIDATE_BOOLEAN),
                        ...($gps['result'] === 'outside'
                            ? ['outside_geofence_reason' => trim($input['outside_geofence_reason'])]
                            : []),
                    ],
                ]);
                $this->photos->store($preparedPhoto, $path);
                $this->createPhoto($tenant, $event, $path, $preparedPhoto, $now);
                $record->load(['shift', 'workLocation', 'events.photo']);
                $body = $this->recordBody($record);
                $this->storeIdempotencyResult(
                    $tenant,
                    $employee,
                    $idempotencyKey,
                    'clock_out',
                    $fingerprint,
                    $record,
                    200,
                    $body,
                );

                return ['status' => 200, 'body' => $body];
            }, 3);
        });
    }

    /**
     * @return array{
     *     occurrence: ?AttendanceRecord,
     *     candidate_work_date: ?string,
     *     timezone: ?string,
     *     can_clock_in: bool,
     *     can_clock_out: bool,
     *     reason: ?string
     * }
     */
    public function today(User $user, Tenant $tenant, DateTimeImmutable $now): array
    {
        [$employee, $link] = $this->readEmployee($user, $tenant);
        $openRecord = AttendanceRecord::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('status', 'clocked_in')
            ->with(['shift', 'workLocation', 'events.photo'])
            ->orderByDesc('work_date')
            ->first();

        if ($openRecord !== null) {
            $locationActive = $openRecord->workLocation?->is_active === true;
            $policySnapshot = $openRecord->rule_snapshot['policy'];
            $policy = $this->policyFromSnapshot($policySnapshot);
            $shift = $this->shiftFromSnapshot($openRecord->rule_snapshot['shift']);
            $departure = $this->calculations->departure(
                $shift,
                $openRecord->scheduled_end_at?->toDateTimeImmutable(),
                $openRecord->scheduled_start_at?->toDateTimeImmutable(),
                $openRecord->clocked_in_at->toDateTimeImmutable(),
                $now,
                $openRecord->rule_snapshot['breaks'],
                $openRecord->shift_kind,
                $openRecord->work_date->toDateString(),
                $openRecord->timezone,
                $policy->missing_clock_out_grace_minutes,
            );
            $linkIsEffective = $link->effective_from->toDateString()
                <= $openRecord->work_date->toDateString();
            $canClockOut = $locationActive
                && $linkIsEffective
                && $now->getTimestamp() <= $departure['closure_at']->getTimestamp();

            return [
                'occurrence' => $openRecord,
                'candidate_work_date' => $openRecord->work_date->toDateString(),
                'timezone' => $openRecord->timezone,
                'can_clock_in' => false,
                'can_clock_out' => $canClockOut,
                'reason' => ! $locationActive
                    ? 'location_not_configured'
                    : ($canClockOut ? null : 'not_eligible'),
            ];
        }

        $resolution = $this->scheduleResolution->resolveForUser($user, $now);
        if (! $resolution['eligible']) {
            return [
                'occurrence' => null,
                'candidate_work_date' => null,
                'timezone' => $resolution['timezone'],
                'can_clock_in' => false,
                'can_clock_out' => false,
                'reason' => in_array($resolution['reason'], [
                    'schedule_assignment_not_found',
                    'schedule_day_not_configured',
                    'non_working_day',
                    'shift_inactive',
                ], true) ? 'not_scheduled' : 'not_eligible',
            ];
        }

        $workDate = (string) $resolution['work_date'];
        $record = AttendanceRecord::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('work_date', $workDate)
            ->with(['shift', 'workLocation', 'events.photo'])
            ->first();
        if ($record?->status === 'completed') {
            return [
                'occurrence' => $record,
                'candidate_work_date' => $workDate,
                'timezone' => $resolution['timezone'],
                'can_clock_in' => false,
                'can_clock_out' => false,
                'reason' => 'completed',
            ];
        }
        if ($record?->status === 'clocked_in') {
            return [
                'occurrence' => $record,
                'candidate_work_date' => $workDate,
                'timezone' => $resolution['timezone'],
                'can_clock_in' => false,
                'can_clock_out' => true,
                'reason' => 'already_clocked_in',
            ];
        }

        $policy = $this->policies->forTenant($tenant);
        $location = $resolution['work_location'];
        $configured = $location instanceof WorkLocation
            && $location->is_active
            && $location->latitude !== null
            && $location->longitude !== null
            && $location->geofence_radius_meters !== null;
        $withinWindow = $this->isWithinClockInWindow($resolution, $policy, $now);

        return [
            'occurrence' => $record,
            'candidate_work_date' => $workDate,
            'timezone' => $resolution['timezone'],
            'can_clock_in' => $configured && $withinWindow && $record === null,
            'can_clock_out' => false,
            'reason' => ! $configured
                ? 'location_not_configured'
                : ($record === null && ! $withinWindow ? 'outside_window' : null),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<AttendanceRecord>
     */
    public function history(User $user, Tenant $tenant, array $filters): LengthAwarePaginator
    {
        [$employee, $link] = $this->readEmployee($user, $tenant);
        $query = AttendanceRecord::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', '>=', $link->effective_from->toDateString())
            ->with(['shift', 'workLocation', 'events.photo']);

        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            if (isset($filters[$field])) {
                $query->whereDate('work_date', $operator, $filters[$field]);
            }
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('work_date')
            ->orderByDesc('created_at')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @return array{0: User, 1: Employee, 2: object, 3: EmployeeUserLink}
     */
    private function lockPrincipal(User $authenticatedUser, Tenant $tenant, bool $allowInactive): array
    {
        $user = User::query()->whereKey($authenticatedUser->getKey())->lockForUpdate()->first();
        if ($user === null || ! $user->isActive() || $user->email_verified_at === null) {
            throw new AttendanceCommandException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
        }

        $candidateLink = EmployeeUserLink::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->first();
        if ($candidateLink === null) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        $employee = Employee::withTrashed()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($candidateLink->employee_id)
            ->lockForUpdate()
            ->first();
        if ($employee === null) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }
        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('role', 'employee')
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();
        if ($membership === null) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        $link = EmployeeUserLink::query()
            ->whereKey($candidateLink->getKey())
            ->where('tenant_id', $tenant->getKey())
            ->where('user_id', $user->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereNull('revoked_at')
            ->whereNull('effective_to')
            ->lockForUpdate()
            ->first();
        if ($link === null) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        if (! $allowInactive && ($employee->trashed() || $employee->status !== 'active')) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_ACTIVE', 403, 'The employee is not active.');
        }

        return [$user, $employee, $membership, $link];
    }

    /**
     * @return array{0: Employee, 1: EmployeeUserLink}
     */
    private function readEmployee(User $user, Tenant $tenant): array
    {
        if (! $user->isActive() || $user->email_verified_at === null) {
            throw new AttendanceCommandException('FORBIDDEN', 403, 'The authenticated account is not eligible.');
        }

        $link = $this->employeeUserLinks->currentForUser($tenant, $user);
        if ($link === null || $link->employee === null) {
            throw new AttendanceCommandException('EMPLOYEE_NOT_LINKED', 404, 'The employee account link was not found.');
        }

        return [$link->employee, $link];
    }

    private function assertLinkEffective(EmployeeUserLink $link, string $workDate): void
    {
        if ($link->effective_from->toDateString() > $workDate) {
            throw new AttendanceCommandException(
                'EMPLOYEE_LINK_NOT_EFFECTIVE',
                403,
                'The employee account link was not effective on this work date.',
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveClockInSchedule(User $user, Tenant $tenant, DateTimeImmutable $now): ?array
    {
        $current = $this->scheduleResolution->resolveForUser($user, $now);
        $candidates = [];
        if ($current['eligible']) {
            $candidates[] = $current;
            $timezone = new DateTimeZone((string) $current['timezone']);
            $previousLocalInstant = $now->setTimezone($timezone)->modify('-1 day');
        }
        $candidateInstants = [
            $now->modify('-24 hours'),
        ];
        if (isset($previousLocalInstant)) {
            $candidateInstants[] = $previousLocalInstant->setTimezone(new DateTimeZone('UTC'));
        }
        foreach ($candidateInstants as $candidateInstant) {
            $candidate = $this->scheduleResolution->resolveForUser($user, $candidateInstant);
            if ($candidate['eligible']) {
                $candidates[] = $candidate;
            }
        }

        $candidates = collect($candidates)
            ->unique(fn (array $candidate): string => $candidate['work_date'].'|'.(
                $candidate['schedule_assignment']?->getKey()
                    ?? $candidate['default_configuration']?->getKey()
            ))
            ->values()
            ->all();

        $matches = array_values(array_filter(
            $candidates,
            fn (array $candidate): bool => $this->isWithinClockInWindow(
                $candidate,
                $this->policies->forTenant($tenant),
                $now,
            ),
        ));

        if (count($matches) > 1) {
            throw new AttendanceCommandException(
                'AMBIGUOUS_SCHEDULE',
                409,
                'More than one scheduled occurrence is eligible for clock-in.',
            );
        }

        return $matches[0] ?? $candidates[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $resolution
     */
    private function assertClockInWindow(
        array $resolution,
        AttendancePolicy $policy,
        DateTimeImmutable $now,
    ): void {
        if (! $this->isWithinClockInWindow($resolution, $policy, $now)) {
            throw new AttendanceCommandException(
                'OUTSIDE_WINDOW',
                422,
                'The current time is outside the permitted clock-in window.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $resolution
     */
    private function isWithinClockInWindow(
        array $resolution,
        AttendancePolicy $policy,
        DateTimeImmutable $now,
    ): bool {
        $shift = $resolution['shift'] ?? null;
        if (! $shift instanceof AttendanceShift) {
            return false;
        }

        if ($shift->kind === AttendanceShift::KIND_FIXED) {
            $start = $resolution['scheduled_start_at'];
            if (! $start instanceof DateTimeImmutable) {
                return false;
            }
        } else {
            if ($shift->earliest_start_time === null || $shift->latest_start_time === null) {
                return false;
            }
            $start = $this->timeResolver->localDateTimeToUtc(
                (string) $resolution['work_date'],
                (string) $shift->earliest_start_time,
                (string) $resolution['timezone'],
            )->modify('-'.(int) $policy->early_clock_in_minutes.' minutes');
            $latest = $this->timeResolver->localDateTimeToUtc(
                (string) $resolution['work_date'],
                (string) $shift->latest_start_time,
                (string) $resolution['timezone'],
            );
            $latestCutoff = $latest->modify('+'.(int) $policy->late_clock_in_cutoff_minutes.' minutes');

            return $now->getTimestamp() >= $start->getTimestamp()
                && $now->getTimestamp() <= $latestCutoff->getTimestamp();
        }

        $earliest = $start->modify('-'.(int) $policy->early_clock_in_minutes.' minutes');
        $latest = $start->modify('+'.(int) $policy->late_clock_in_cutoff_minutes.' minutes');

        return $now->getTimestamp() >= $earliest->getTimestamp()
            && $now->getTimestamp() <= $latest->getTimestamp();
    }

    private function assertCaptureFreshness(
        DateTimeImmutable $capturedAt,
        DateTimeImmutable $now,
        AttendancePolicy $policy,
    ): void {
        $age = (float) $now->format('U.u') - (float) $capturedAt->format('U.u');
        if ($age < 0 || $age > $policy->capture_freshness_seconds) {
            throw new AttendanceCommandException(
                'STALE_CAPTURE',
                422,
                'The submitted location capture is stale or in the future.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $photo
     */
    private function assertPhotoWithinPolicy(array $photo, AttendancePolicy $policy): void
    {
        if ($photo['source_size_bytes'] > $policy->selfie_max_bytes) {
            throw new AttendanceCommandException(
                'INVALID_SELFIE',
                422,
                'The selfie exceeds the tenant attendance policy size limit.',
            );
        }
    }

    private function parseCapturedAt(string $value): DateTimeImmutable
    {
        if (! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/i', $value)) {
            throw new AttendanceCommandException(
                'INVALID_CAPTURE_TIME',
                422,
                'The capture timestamp must include an RFC 3339 timezone offset.',
            );
        }

        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $photo
     */
    private function fingerprint(
        string $command,
        array $input,
        DateTimeImmutable $capturedAt,
        array $photo,
    ): string {
        $canonical = [
            'command' => $command,
            'latitude' => sprintf('%.7F', (float) $input['latitude']),
            'longitude' => sprintf('%.7F', (float) $input['longitude']),
            'accuracy_meters' => sprintf('%.2F', (float) $input['accuracy_meters']),
            'captured_at' => $capturedAt->format('Y-m-d\TH:i:s.u\Z'),
            'device_id' => (string) ($input['device_id'] ?? ''),
            'is_mock_location' => filter_var($input['is_mock_location'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'selfie_sha256' => $photo['source_sha256'],
        ];
        if (isset($input['outside_geofence_reason']) && trim($input['outside_geofence_reason']) !== '') {
            $canonical['outside_geofence_reason'] = trim($input['outside_geofence_reason']);
        }

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    private function validateIdempotencyKey(string $key): void
    {
        if (preg_match('/\A[\x21-\x7E]{1,128}\z/', $key) !== 1) {
            throw new AttendanceCommandException(
                'INVALID_IDEMPOTENCY_KEY',
                422,
                'The Idempotency-Key header must contain 1 to 128 printable ASCII characters.',
            );
        }
    }

    /**
     * @return array{status: 200, body: array<string, mixed>}|null
     */
    private function findIdempotentResult(
        Tenant $tenant,
        Employee $employee,
        string $key,
        string $command,
        string $fingerprint,
    ): ?array {
        $existing = AttendanceIdempotencyKey::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->where('key', $key)
            ->lockForUpdate()
            ->first();
        if ($existing === null) {
            return null;
        }
        if ($existing->command_type !== $command || ! hash_equals($existing->request_fingerprint, $fingerprint)) {
            throw new AttendanceCommandException(
                'IDEMPOTENCY_KEY_REUSED',
                409,
                'The Idempotency-Key was already used for a different request.',
            );
        }

        return ['status' => 200, 'body' => $existing->response_body];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function storeIdempotencyResult(
        Tenant $tenant,
        Employee $employee,
        string $key,
        string $command,
        string $fingerprint,
        AttendanceRecord $record,
        int $status,
        array $body,
    ): void {
        AttendanceIdempotencyKey::query()->create([
            'tenant_id' => $tenant->getKey(),
            'employee_id' => $employee->getKey(),
            'key' => $key,
            'command_type' => $command,
            'request_fingerprint' => $fingerprint,
            'attendance_record_id' => $record->getKey(),
            'response_status' => $status,
            'response_body' => $body,
        ]);
    }

    /**
     * @param  array<string, mixed>  $photo
     */
    private function createPhoto(
        Tenant $tenant,
        AttendanceEvent $event,
        string $path,
        array $photo,
        DateTimeImmutable $now,
    ): void {
        AttendancePhoto::query()->create([
            'tenant_id' => $tenant->getKey(),
            'attendance_event_id' => $event->getKey(),
            'storage_path' => $path,
            'mime_type' => $photo['mime_type'],
            'size_bytes' => $photo['size_bytes'],
            'sha256' => $photo['sha256'],
            'width' => $photo['width'],
            'height' => $photo['height'],
            'uploaded_at' => $this->databaseTime($now),
        ]);
    }

    private function withPhotoIntent(Tenant $tenant, array $photo, callable $command): array
    {
        return $this->photoRecovery->withLock(function () use ($tenant, $photo, $command): array {
            $tenantId = (string) $tenant->getKey();
            $path = $this->photos->newPath($photo, $tenantId);
            $intentId = $this->photoRecovery->createIntent($tenantId, $path);
            try {
                $result = $command($path, $intentId);
            } catch (Throwable $original) {
                try {
                    $this->photoRecovery->reconcile($tenantId, $intentId);
                } catch (Throwable $cleanupException) {
                    $this->photoRecovery->reportFailure($tenantId, $intentId, $cleanupException);
                    throw new RuntimeException(
                        'The attendance transaction failed and its private image could not be reconciled.',
                        0,
                        $original,
                    );
                }

                throw $original;
            }

            try {
                $this->photoRecovery->reconcile($tenantId, $intentId);
            } catch (Throwable $exception) {
                $this->photoRecovery->reportFailure($tenantId, $intentId, $exception);
            }

            return $result;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function recordBody(AttendanceRecord $record): array
    {
        return ['data' => (new AttendanceRecordResource($record))->resolve()];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function policyFromSnapshot(array $snapshot): AttendancePolicy
    {
        return (new AttendancePolicy)->forceFill($snapshot);
    }

    /**
     * @return array<string, int|float>
     */
    private function policySnapshot(AttendancePolicy $policy): array
    {
        return [
            'max_gps_accuracy_meters' => (float) $policy->max_gps_accuracy_meters,
            'capture_freshness_seconds' => $policy->capture_freshness_seconds,
            'early_clock_in_minutes' => $policy->early_clock_in_minutes,
            'late_clock_in_cutoff_minutes' => $policy->late_clock_in_cutoff_minutes,
            'missing_clock_out_grace_minutes' => $policy->missing_clock_out_grace_minutes,
            'selfie_max_bytes' => $policy->selfie_max_bytes,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function shiftFromSnapshot(array $snapshot): AttendanceShift
    {
        return (new AttendanceShift)->forceFill($snapshot);
    }

    private function snapshotLocation(AttendanceRecord $record, ?WorkLocation $currentLocation): WorkLocation
    {
        $location = new WorkLocation;
        $location->forceFill([
            'id' => $record->work_location_id,
            'is_active' => $currentLocation?->is_active ?? false,
            'latitude' => $record->location_latitude,
            'longitude' => $record->location_longitude,
            'geofence_radius_meters' => $record->geofence_radius_meters,
        ]);

        return $location;
    }

    private function databaseTime(DateTimeImmutable $dateTime): string
    {
        return $dateTime
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.u');
    }
}
