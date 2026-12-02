<?php

namespace App\Services\Attendance;

use App\Models\AttendanceLocationSetting;
use App\Models\AttendanceShift;
use App\Models\AttendanceShiftBreak;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AttendanceSchedulingService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly AdditionalLocationAssignmentService $additionalLocations,
    ) {}

    public function locationSettings(string $workLocationId): AttendanceLocationSetting
    {
        return AttendanceLocationSetting::query()
            ->where('tenant_id', $this->tenantId())
            ->where('work_location_id', $workLocationId)
            ->firstOrFail();
    }

    /**
     * @param  array{timezone: string}  $attributes
     */
    public function saveLocationSettings(
        string $workLocationId,
        array $attributes,
    ): AttendanceLocationSetting {
        return DB::transaction(function () use ($workLocationId, $attributes): AttendanceLocationSetting {
            $tenantId = $this->tenantId();
            $location = WorkLocation::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($workLocationId);

            if (DB::table('attendance_default_configurations')
                ->where('tenant_id', $tenantId)->where('work_location_id', $location->getKey())->exists()) {
                throw ValidationException::withMessages([
                    'timezone' => 'A location used by an attendance default cannot be changed.',
                ]);
            }

            $timezone = $attributes['timezone'];
            if (! $this->timeResolver->isValidIanaTimezone($timezone)) {
                throw ValidationException::withMessages([
                    'timezone' => 'The timezone must be a valid IANA timezone identifier.',
                ]);
            }

            $setting = AttendanceLocationSetting::query()
                ->where('tenant_id', $tenantId)
                ->where('work_location_id', $location->getKey())
                ->lockForUpdate()
                ->first();

            if (($setting === null || $setting->timezone !== $timezone)
                && $this->additionalLocations->hasCurrentOrFutureAssignments($location)) {
                throw ValidationException::withMessages([
                    'timezone' => 'A location with current or future attendance assignments cannot change timezone.',
                ]);
            }

            if ($setting === null) {
                return AttendanceLocationSetting::query()->create([
                    'tenant_id' => $tenantId,
                    'work_location_id' => $location->getKey(),
                    'timezone' => $timezone,
                ]);
            }

            $setting->timezone = $timezone;
            $setting->save();

            return $setting->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<AttendanceShift>
     */
    public function shifts(array $filters): LengthAwarePaginator
    {
        $validated = $this->validatedListFilters($filters);
        $query = AttendanceShift::query()
            ->where('tenant_id', $this->tenantId())
            ->with('breaks');
        $this->applyListFilters($query, $validated);

        return $query->orderBy('code')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();
    }

    public function shift(string $id): AttendanceShift
    {
        return AttendanceShift::query()
            ->where('tenant_id', $this->tenantId())
            ->with('breaks')
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createShift(array $attributes): AttendanceShift
    {
        return DB::transaction(function () use ($attributes): AttendanceShift {
            $tenantId = $this->tenantId();
            $shiftAttributes = $this->normalizeShiftAttributes($attributes);
            $breaks = array_values($attributes['breaks']);
            $this->validateShiftDefinition($shiftAttributes, $breaks);
            $this->ensureUniqueCode('attendance_shifts', $shiftAttributes['code']);

            $shift = AttendanceShift::query()->create([
                ...$shiftAttributes,
                'tenant_id' => $tenantId,
            ]);
            $this->replaceBreaks($shift, $breaks);

            return $shift->load('breaks');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateShift(string $id, array $attributes): AttendanceShift
    {
        return DB::transaction(function () use ($id, $attributes): AttendanceShift {
            $shift = AttendanceShift::query()
                ->where('tenant_id', $this->tenantId())
                ->with('breaks')
                ->lockForUpdate()
                ->findOrFail($id);
            if (DB::table('attendance_default_configurations as defaults')
                ->join('attendance_work_schedule_days as days', function ($join): void {
                    $join->on('days.tenant_id', '=', 'defaults.tenant_id')
                        ->on('days.work_schedule_id', '=', 'defaults.work_schedule_id');
                })
                ->where('defaults.tenant_id', $this->tenantId())->where('days.shift_id', $id)->exists()) {
                throw ValidationException::withMessages([
                    'shift' => 'A shift used by an attendance default cannot be changed.',
                ]);
            }
            $shiftAttributes = $this->normalizeShiftAttributes($attributes, $shift);
            $breaks = array_key_exists('breaks', $attributes)
                ? array_values($attributes['breaks'])
                : $this->breakAttributes($shift->breaks);

            $this->validateShiftDefinition($shiftAttributes, $breaks);
            if ($shiftAttributes['code'] !== $shift->code) {
                $this->ensureUniqueCode('attendance_shifts', $shiftAttributes['code'], $id);
            }

            $shift->fill($shiftAttributes)->save();
            if (array_key_exists('breaks', $attributes)) {
                $this->replaceBreaks($shift, $breaks);
            }

            return $shift->refresh()->load('breaks');
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<AttendanceWorkSchedule>
     */
    public function schedules(array $filters): LengthAwarePaginator
    {
        $validated = $this->validatedListFilters($filters);
        $query = AttendanceWorkSchedule::query()->where('tenant_id', $this->tenantId());
        $this->applyListFilters($query, $validated);
        $paginator = $query->orderBy('code')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $this->attachScheduleDays($paginator->getCollection());

        return $paginator;
    }

    public function schedule(string $id): AttendanceWorkSchedule
    {
        $schedule = AttendanceWorkSchedule::query()
            ->where('tenant_id', $this->tenantId())
            ->findOrFail($id);
        $this->attachScheduleDays(new Collection([$schedule]));

        return $schedule;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createSchedule(array $attributes): AttendanceWorkSchedule
    {
        return DB::transaction(function () use ($attributes): AttendanceWorkSchedule {
            $tenantId = $this->tenantId();
            $days = $this->validatedScheduleDays(array_values($attributes['days']), $tenantId);
            $this->ensureUniqueCode('attendance_work_schedules', $attributes['code']);

            $schedule = AttendanceWorkSchedule::query()->create([
                'tenant_id' => $tenantId,
                'code' => $attributes['code'],
                'name' => $attributes['name'],
                'is_active' => $attributes['is_active'] ?? true,
            ]);
            $this->replaceScheduleDays($schedule, $days);

            return $this->schedule((string) $schedule->getKey());
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateSchedule(string $id, array $attributes): AttendanceWorkSchedule
    {
        return DB::transaction(function () use ($id, $attributes): AttendanceWorkSchedule {
            $schedule = AttendanceWorkSchedule::query()
                ->where('tenant_id', $this->tenantId())
                ->lockForUpdate()
                ->findOrFail($id);
            if (DB::table('attendance_default_configurations')
                ->where('tenant_id', $this->tenantId())->where('work_schedule_id', $id)->exists()) {
                throw ValidationException::withMessages([
                    'schedule' => 'A schedule used by an attendance default cannot be changed.',
                ]);
            }
            if (isset($attributes['code']) && $attributes['code'] !== $schedule->code) {
                $this->ensureUniqueCode('attendance_work_schedules', $attributes['code'], $id);
            }

            if (array_key_exists('days', $attributes)) {
                $days = $this->validatedScheduleDays(array_values($attributes['days']), $this->tenantId());
            }

            $schedule->fill(array_intersect_key($attributes, array_flip(['code', 'name', 'is_active'])))->save();
            if (isset($days)) {
                $this->replaceScheduleDays($schedule, $days);
            }

            return $this->schedule((string) $schedule->getKey());
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<EmployeeScheduleAssignment>
     */
    public function scheduleAssignmentHistory(string $employeeId, array $filters = []): LengthAwarePaginator
    {
        $validated = $this->validatedListFilters($filters);
        $this->employee($employeeId);

        return EmployeeScheduleAssignment::query()
            ->where('tenant_id', $this->tenantId())
            ->where('employee_id', $employeeId)
            ->with('workSchedule')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function assignSchedule(
        string $employeeId,
        array $attributes,
        User $actor,
    ): EmployeeScheduleAssignment {
        return DB::transaction(function () use ($employeeId, $attributes, $actor): EmployeeScheduleAssignment {
            $tenantId = $this->tenantId();
            $employee = $this->employee($employeeId, true);
            if ($employee->status !== 'active') {
                throw ValidationException::withMessages([
                    'employee' => 'Only active employees may receive a schedule assignment.',
                ]);
            }

            $effectiveFrom = Carbon::createFromFormat('!Y-m-d', $attributes['effective_from']);
            $effectiveTo = empty($attributes['effective_to'])
                ? null
                : Carbon::createFromFormat('!Y-m-d', $attributes['effective_to']);
            if ($effectiveTo !== null && $effectiveTo->lessThan($effectiveFrom)) {
                throw ValidationException::withMessages([
                    'effective_to' => 'The end date must be on or after the start date.',
                ]);
            }
            if (Carbon::parse($employee->join_date)->greaterThan($effectiveFrom)) {
                throw ValidationException::withMessages([
                    'effective_from' => 'A schedule cannot begin before the employee joining date.',
                ]);
            }

            $schedule = AttendanceWorkSchedule::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($attributes['work_schedule_id']);
            if (! $schedule->is_active) {
                throw ValidationException::withMessages([
                    'work_schedule_id' => 'The selected schedule is inactive.',
                ]);
            }

            $this->validateHrAssignmentAt($employee, $effectiveFrom);
            $existingAssignments = EmployeeScheduleAssignment::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $employee->getKey())
                ->orderBy('effective_from')
                ->lockForUpdate()
                ->get();
            $this->closeReplacedOpenAssignment(
                $existingAssignments,
                $effectiveFrom,
                $effectiveTo,
            );
            $this->assertNoScheduleAssignmentOverlap(
                $employee,
                $effectiveFrom,
                $effectiveTo,
            );

            return EmployeeScheduleAssignment::query()->create([
                'tenant_id' => $tenantId,
                'employee_id' => $employee->getKey(),
                'work_schedule_id' => $schedule->getKey(),
                'effective_from' => $effectiveFrom->toDateString(),
                'effective_to' => $effectiveTo?->toDateString(),
                'created_by_user_id' => $actor->getAuthIdentifier(),
            ])->load('workSchedule');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeShiftAttributes(
        array $attributes,
        ?AttendanceShift $existing = null,
    ): array {
        $fields = [
            'code',
            'name',
            'kind',
            'start_time',
            'end_time',
            'ends_next_day',
            'earliest_start_time',
            'latest_start_time',
            'core_start_time',
            'core_end_time',
            'required_work_minutes',
            'late_grace_minutes',
            'early_departure_grace_minutes',
            'is_active',
        ];
        $normalized = $existing?->only($fields) ?? [
            'late_grace_minutes' => 0,
            'early_departure_grace_minutes' => 0,
            'is_active' => true,
        ];

        foreach ($fields as $field) {
            if (array_key_exists($field, $attributes)) {
                $normalized[$field] = $attributes[$field];
            }
        }

        foreach ([
            'start_time',
            'end_time',
            'earliest_start_time',
            'latest_start_time',
            'core_start_time',
            'core_end_time',
        ] as $field) {
            if (isset($normalized[$field])) {
                $normalized[$field] = substr((string) $normalized[$field], 0, 5).':00';
            }
        }

        if (isset($normalized['code'])) {
            $normalized['code'] = strtoupper(trim((string) $normalized['code']));
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $shift
     * @param  list<array<string, mixed>>  $breaks
     */
    private function validateShiftDefinition(array $shift, array $breaks): void
    {
        $errors = [];
        $fixedFields = ['start_time', 'end_time', 'ends_next_day'];
        $flexibleFields = [
            'earliest_start_time',
            'latest_start_time',
            'core_start_time',
            'core_end_time',
            'required_work_minutes',
        ];
        $duration = null;

        if (($shift['kind'] ?? null) === AttendanceShift::KIND_FIXED) {
            foreach ($fixedFields as $field) {
                if (! array_key_exists($field, $shift) || $shift[$field] === null) {
                    $errors[$field] = 'This field is required for a fixed shift.';
                }
            }
            foreach ($flexibleFields as $field) {
                if (($shift[$field] ?? null) !== null) {
                    $errors[$field] = 'Flexible shift fields are not allowed for a fixed shift.';
                }
            }

            if (! isset($errors['start_time'], $errors['end_time'], $errors['ends_next_day'])) {
                $start = $this->minuteOfDay($shift['start_time']);
                $end = $this->minuteOfDay($shift['end_time']);
                $duration = $end - $start + ($shift['ends_next_day'] ? 1440 : 0);
                if ($duration <= 0) {
                    $errors['end_time'] = 'The fixed shift must end after it starts.';
                }
            }
        } elseif (($shift['kind'] ?? null) === AttendanceShift::KIND_FLEXIBLE) {
            foreach ($flexibleFields as $field) {
                if (! array_key_exists($field, $shift) || $shift[$field] === null) {
                    $errors[$field] = 'This field is required for a flexible shift.';
                }
            }
            foreach ($fixedFields as $field) {
                if (($shift[$field] ?? null) !== null) {
                    $errors[$field] = 'Fixed shift fields are not allowed for a flexible shift.';
                }
            }

            if (count($errors) === 0) {
                $earliest = $this->minuteOfDay($shift['earliest_start_time']);
                $latest = $this->minuteOfDay($shift['latest_start_time']);
                $coreStart = $this->minuteOfDay($shift['core_start_time']);
                $coreEnd = $this->minuteOfDay($shift['core_end_time']);
                if ($earliest > $latest) {
                    $errors['latest_start_time'] = 'The latest start must not precede the earliest start.';
                }
                if ($coreStart >= $coreEnd) {
                    $errors['core_end_time'] = 'Core hours must end after they start on the same local day.';
                }
                $duration = (int) $shift['required_work_minutes'];
            }
        } else {
            $errors['kind'] = 'The shift kind must be fixed or flexible.';
        }

        if (count($breaks) > 10) {
            $errors['breaks'] = 'A shift may contain at most 10 breaks.';
        }

        $unpaidBreakMinutes = 0;
        foreach ($breaks as $break) {
            $start = (int) ($break['start_offset_minutes'] ?? -1);
            $end = (int) ($break['end_offset_minutes'] ?? -1);
            if ($end <= $start) {
                $errors['breaks'] = 'Each break must end after it starts.';

                continue;
            }
            if (! (bool) ($break['is_paid'] ?? false)) {
                $unpaidBreakMinutes += $end - $start;
            }
        }

        if (($shift['kind'] ?? null) === AttendanceShift::KIND_FLEXIBLE && $duration !== null) {
            $duration += $unpaidBreakMinutes;
        }

        $previousEnd = -1;
        foreach ($breaks as $break) {
            $start = (int) ($break['start_offset_minutes'] ?? -1);
            $end = (int) ($break['end_offset_minutes'] ?? -1);
            if ($start < $previousEnd) {
                $errors['breaks'] = 'Breaks must be ordered and must not overlap.';
            }
            if ($duration !== null && $end > $duration) {
                $errors['breaks'] = 'Each break must fit within the shift duration.';
            }
            $previousEnd = $end;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $breaks
     */
    private function replaceBreaks(AttendanceShift $shift, array $breaks): void
    {
        AttendanceShiftBreak::query()
            ->where('tenant_id', $shift->tenant_id)
            ->where('shift_id', $shift->getKey())
            ->delete();

        foreach ($breaks as $index => $break) {
            AttendanceShiftBreak::query()->create([
                'tenant_id' => $shift->tenant_id,
                'shift_id' => $shift->getKey(),
                'start_offset_minutes' => (int) $break['start_offset_minutes'],
                'end_offset_minutes' => (int) $break['end_offset_minutes'],
                'is_paid' => (bool) $break['is_paid'],
                'sort_order' => $index + 1,
            ]);
        }
    }

    /**
     * @param  Collection<int, AttendanceShiftBreak>  $breaks
     * @return list<array{start_offset_minutes: int, end_offset_minutes: int, is_paid: bool}>
     */
    private function breakAttributes(Collection $breaks): array
    {
        return $breaks->map(fn (AttendanceShiftBreak $break): array => [
            'start_offset_minutes' => (int) $break->start_offset_minutes,
            'end_offset_minutes' => (int) $break->end_offset_minutes,
            'is_paid' => (bool) $break->is_paid,
        ])->all();
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<array{day_of_week: int, is_working_day: bool, shift_id: ?string}>
     */
    private function validatedScheduleDays(array $days, string $tenantId): array
    {
        if (count($days) !== 7) {
            throw ValidationException::withMessages([
                'days' => 'A weekly schedule must define exactly seven distinct weekdays.',
            ]);
        }

        $normalized = [];
        $seen = [];
        foreach ($days as $day) {
            $weekday = (int) ($day['day_of_week'] ?? 0);
            $isWorkingDay = (bool) ($day['is_working_day'] ?? false);
            $shiftId = $day['shift_id'] ?? null;

            if ($weekday < 1 || $weekday > 7 || isset($seen[$weekday])) {
                throw ValidationException::withMessages([
                    'days' => 'A weekly schedule must define each ISO weekday exactly once.',
                ]);
            }
            if ($isWorkingDay !== ($shiftId !== null)) {
                throw ValidationException::withMessages([
                    'days' => 'Working weekdays require a shift, and nonworking weekdays require a null shift.',
                ]);
            }
            if ($shiftId !== null && AttendanceShift::query()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereKey($shiftId)
                ->exists() === false) {
                throw ValidationException::withMessages([
                    'days' => 'Each selected shift must be active in the current tenant.',
                ]);
            }

            $seen[$weekday] = true;
            $normalized[] = [
                'day_of_week' => $weekday,
                'is_working_day' => $isWorkingDay,
                'shift_id' => $shiftId,
            ];
        }

        usort($normalized, fn (array $first, array $second): int => $first['day_of_week'] <=> $second['day_of_week']);

        return $normalized;
    }

    /**
     * @param  list<array{day_of_week: int, is_working_day: bool, shift_id: ?string}>  $days
     */
    private function replaceScheduleDays(AttendanceWorkSchedule $schedule, array $days): void
    {
        $tenantId = (string) $schedule->tenant_id;
        $scheduleId = (string) $schedule->getKey();
        DB::table('attendance_work_schedule_days')
            ->where('tenant_id', $tenantId)
            ->where('work_schedule_id', $scheduleId)
            ->delete();

        $now = now();
        DB::table('attendance_work_schedule_days')->insert(array_map(
            fn (array $day): array => [
                'tenant_id' => $tenantId,
                'work_schedule_id' => $scheduleId,
                'day_of_week' => $day['day_of_week'],
                'is_working_day' => $day['is_working_day'],
                'shift_id' => $day['shift_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $days,
        ));
    }

    /**
     * @param  Collection<int, AttendanceWorkSchedule>  $schedules
     */
    private function attachScheduleDays(Collection $schedules): void
    {
        $ids = $schedules->modelKeys();
        if ($ids === []) {
            return;
        }

        $days = DB::table('attendance_work_schedule_days')
            ->where('tenant_id', $this->tenantId())
            ->whereIn('work_schedule_id', $ids)
            ->orderBy('day_of_week')
            ->get()
            ->groupBy('work_schedule_id');

        foreach ($schedules as $schedule) {
            $schedule->setRelation('scheduleDays', $days->get($schedule->getKey(), collect()));
        }
    }

    private function validateHrAssignmentAt(Employee $employee, Carbon $date): void
    {
        $assignments = EmployeeAssignment::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->getKey())
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->get();

        if ($assignments->count() !== 1) {
            throw ValidationException::withMessages([
                'effective_from' => 'The employee must have exactly one effective HR assignment on the schedule start date.',
            ]);
        }

        $workLocationId = $assignments->first()->work_location_id;
        if ($workLocationId === null) {
            throw ValidationException::withMessages([
                'effective_from' => 'The employee must have a work location on the schedule start date.',
            ]);
        }

        $location = WorkLocation::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('is_active', true)
            ->with('attendanceSettings')
            ->find($workLocationId);
        if ($location === null || $location->attendanceSettings === null
            || ! $this->timeResolver->isValidIanaTimezone($location->attendanceSettings->timezone)) {
            throw ValidationException::withMessages([
                'effective_from' => 'The employee must have an active work location with a valid attendance timezone.',
            ]);
        }
    }

    /**
     * @param  Collection<int, EmployeeScheduleAssignment>  $existing
     */
    private function closeReplacedOpenAssignment(
        Collection $existing,
        Carbon $effectiveFrom,
        ?Carbon $effectiveTo,
    ): void {
        foreach ($existing as $assignment) {
            $startsBeforeNew = $assignment->effective_from->lessThan($effectiveFrom);
            $overlapsNew = $assignment->effective_to === null
                || $assignment->effective_to->greaterThanOrEqualTo($effectiveFrom);

            if ($startsBeforeNew && $overlapsNew && $assignment->effective_to === null) {
                $assignment->effective_to = $effectiveFrom->copy()->subDay()->toDateString();
                $assignment->save();

                continue;
            }

            if ($this->datesOverlap(
                $assignment->effective_from,
                $assignment->effective_to,
                $effectiveFrom,
                $effectiveTo,
            )) {
                throw ValidationException::withMessages([
                    'effective_from' => 'The schedule assignment overlaps an existing effective date range.',
                ]);
            }
        }
    }

    private function assertNoScheduleAssignmentOverlap(
        Employee $employee,
        Carbon $effectiveFrom,
        ?Carbon $effectiveTo,
    ): void {
        $query = EmployeeScheduleAssignment::query()
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->getKey())
            ->whereDate('effective_from', '<=', $effectiveTo?->toDateString() ?? '9999-12-31')
            ->where(fn (Builder $builder) => $builder->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $effectiveFrom->toDateString()))
            ->lockForUpdate();

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'effective_from' => 'The schedule assignment overlaps an existing effective date range.',
            ]);
        }
    }

    private function datesOverlap(
        Carbon $firstFrom,
        ?Carbon $firstTo,
        Carbon $secondFrom,
        ?Carbon $secondTo,
    ): bool {
        return $firstFrom->lessThanOrEqualTo($secondTo ?? Carbon::create(9999, 12, 31))
            && ($firstTo === null || $firstTo->greaterThanOrEqualTo($secondFrom));
    }

    private function employee(string $id, bool $lock = false): Employee
    {
        $query = Employee::query()->where('tenant_id', $this->tenantId());
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function validatedListFilters(array $filters): array
    {
        return Validator::make($filters, [
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'is_active' => ['sometimes', 'boolean'],
        ])->validate();
    }

    /**
     * @param  Builder<AttendanceShift|AttendanceWorkSchedule>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyListFilters(Builder $query, array $filters): void
    {
        if (isset($filters['search'])) {
            $search = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn (Builder $builder) => $builder
                ->where('code', 'like', $search)
                ->orWhere('name', 'like', $search));
        }
        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOL));
        }
    }

    private function ensureUniqueCode(string $table, string $code, ?string $exceptId = null): void
    {
        $query = DB::table($table)
            ->where('tenant_id', $this->tenantId())
            ->where('code', $code);
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => 'This code is already in use for the tenant.',
            ]);
        }
    }

    private function minuteOfDay(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hour * 60) + $minute;
    }

    private function tenantId(): string
    {
        /** @var Tenant $tenant */
        $tenant = $this->tenantContext->current();

        return (string) $tenant->getKey();
    }
}
