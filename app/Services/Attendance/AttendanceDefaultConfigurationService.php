<?php

namespace App\Services\Attendance;

use App\Models\AttendanceConfigurationEvent;
use App\Models\AttendanceDefaultConfiguration;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class AttendanceDefaultConfigurationService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly AttendanceSchedulingService $scheduling,
    ) {}

    /**
     * @return array{
     *     active: ?AttendanceDefaultConfiguration,
     *     upcoming: ?AttendanceDefaultConfiguration,
     *     next_effective_from: ?string
     * }
     */
    public function overview(?DateTimeImmutable $at = null): array
    {
        $tenantId = (string) $this->tenantContext->current()->getKey();
        $instant = ($at ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $versions = AttendanceDefaultConfiguration::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();

        $active = null;
        $upcoming = null;
        foreach ($versions as $version) {
            $timezone = $this->validTimezone($version->company_timezone);
            $localDate = Carbon::instance($instant)->setTimezone($timezone)->toDateString();
            if ($version->effective_from->toDateString() <= $localDate) {
                $active ??= $version;
            } elseif ($upcoming === null
                || $version->effective_from->lessThan($upcoming->effective_from)) {
                $upcoming = $version;
            }
        }

        return [
            'active' => $active === null ? null : $this->loadRelations($active),
            'upcoming' => $upcoming === null ? null : $this->loadRelations($upcoming),
            'next_effective_from' => $this->nextEffectiveFrom($versions),
        ];
    }

    public function forInstant(DateTimeImmutable $at): ?AttendanceDefaultConfiguration
    {
        $tenantId = (string) $this->tenantContext->current()->getKey();
        $instant = $at->setTimezone(new DateTimeZone('UTC'));
        $versions = AttendanceDefaultConfiguration::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();

        foreach ($versions as $version) {
            $timezone = $this->validTimezone($version->company_timezone);
            $localDate = Carbon::instance($instant)->setTimezone($timezone)->toDateString();
            if ($version->effective_from->toDateString() <= $localDate) {
                return $this->loadRelations($version);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, User $actor): AttendanceDefaultConfiguration
    {
        $tenant = $this->tenantContext->current();

        return DB::transaction(function () use ($attributes, $actor, $tenant): AttendanceDefaultConfiguration {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->firstOrFail();
            $location = WorkLocation::query()
                ->where('tenant_id', $tenant->getKey())
                ->with('attendanceSettings')
                ->lockForUpdate()
                ->find($attributes['work_location_id']);
            if ($location === null || ! $location->is_active
                || $location->latitude === null || $location->longitude === null
                || $location->geofence_radius_meters === null
                || $location->geofence_radius_meters <= 0
                || $location->attendanceSettings === null) {
                throw ValidationException::withMessages([
                    'work_location_id' => 'The location must be active and have a geofence and attendance timezone.',
                ]);
            }

            $timezone = $location->attendanceSettings->timezone;
            if (! $this->timeResolver->isValidIanaTimezone($timezone)) {
                throw ValidationException::withMessages([
                    'work_location_id' => 'The location must have a valid attendance timezone.',
                ]);
            }

            $schedule = AttendanceWorkSchedule::query()
                ->where('tenant_id', $tenant->getKey())
                ->lockForUpdate()
                ->find($attributes['work_schedule_id']);
            if ($schedule === null || ! $schedule->is_active) {
                throw ValidationException::withMessages([
                    'work_schedule_id' => 'The schedule must be active in the current tenant.',
                ]);
            }
            $schedule = $this->scheduling->schedule((string) $schedule->getKey());
            $days = $schedule->getRelation('scheduleDays');
            if ($days->count() !== 7) {
                throw ValidationException::withMessages([
                    'work_schedule_id' => 'The schedule must define all seven weekdays.',
                ]);
            }
            $shiftIds = $days->where('is_working_day', true)
                ->pluck('shift_id')->filter()->unique()->values();
            if ($days->contains(fn (object $day): bool => (bool) $day->is_working_day
                    && $day->shift_id === null)
                || ($shiftIds->isNotEmpty()
                    && AttendanceShift::query()
                        ->where('tenant_id', $tenant->getKey())
                        ->where('is_active', true)
                        ->whereIn('id', $shiftIds)
                        ->count() !== $shiftIds->count())) {
                throw ValidationException::withMessages([
                    'work_schedule_id' => 'The schedule must use active shifts for all working days.',
                ]);
            }

            $latest = AttendanceDefaultConfiguration::query()
                ->where('tenant_id', $tenant->getKey())
                ->orderByDesc('effective_from')
                ->lockForUpdate()
                ->first();
            $today = Carbon::now($timezone)->startOfDay();
            $effectiveFrom = $latest === null
                ? $today->toDateString()
                : max(
                    $today->toDateString(),
                    $latest->effective_from->copy()->addDay()->toDateString(),
                );

            $configuration = AttendanceDefaultConfiguration::query()->create([
                'tenant_id' => $tenant->getKey(),
                'work_schedule_id' => $schedule->getKey(),
                'work_location_id' => $location->getKey(),
                'effective_from' => $effectiveFrom,
                'company_timezone' => $timezone,
                'created_by_user_id' => $actor->getKey(),
            ]);

            AttendanceConfigurationEvent::query()->create([
                'tenant_id' => $tenant->getKey(),
                'actor_user_id' => $actor->getKey(),
                'subject_type' => 'attendance_default_configuration',
                'subject_id' => (string) $configuration->getKey(),
                'event_type' => 'created',
                'changed_fields' => [
                    'work_schedule_id',
                    'work_location_id',
                    'effective_from',
                    'company_timezone',
                ],
                'occurred_at' => now('UTC'),
            ]);

            return $this->loadRelations($configuration);
        });
    }

    /**
     * @param  Collection<int, AttendanceDefaultConfiguration>  $versions
     */
    private function nextEffectiveFrom(Collection $versions): ?string
    {
        $latest = $versions->first();
        if ($latest === null) {
            return null;
        }

        $timezone = $this->validTimezone($latest->company_timezone);
        $today = Carbon::now($timezone)->toDateString();
        $afterLatest = $latest->effective_from->copy()->addDay()->toDateString();

        return max($today, $afterLatest);
    }

    private function validTimezone(string $timezone): DateTimeZone
    {
        if (! $this->timeResolver->isValidIanaTimezone($timezone)) {
            throw new LogicException('An attendance default has an invalid company timezone.');
        }

        return new DateTimeZone($timezone);
    }

    private function loadRelations(
        AttendanceDefaultConfiguration $configuration,
    ): AttendanceDefaultConfiguration {
        $location = WorkLocation::query()
            ->where('tenant_id', $configuration->tenant_id)
            ->with('attendanceSettings')
            ->findOrFail($configuration->work_location_id);
        $schedule = $this->scheduling->schedule((string) $configuration->work_schedule_id);

        return $configuration
            ->setRelation('workLocation', $location)
            ->setRelation('workSchedule', $schedule);
    }
}
