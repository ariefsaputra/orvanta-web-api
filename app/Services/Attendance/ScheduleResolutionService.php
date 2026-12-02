<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDefaultConfiguration;
use App\Models\AttendanceShift;
use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeScheduleAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ScheduleResolutionService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly EmployeeUserLinkService $employeeUserLinks,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly AttendanceDefaultConfigurationService $defaultConfigurations,
    ) {}

    /**
     * Resolve the authenticated employee's schedule for an instant. An overnight
     * shift is returned only for the local date on which that shift starts.
     *
     * @return array{
     *     eligible: bool,
     *     reason: ?string,
     *     employee: ?Employee,
     *     employee_assignment: ?EmployeeAssignment,
     *     work_location: ?WorkLocation,
     *     default_configuration: ?AttendanceDefaultConfiguration,
     *     timezone: ?string,
     *     work_date: ?string,
     *     schedule_assignment: ?EmployeeScheduleAssignment,
     *     work_schedule: ?AttendanceWorkSchedule,
     *     day_of_week: ?int,
     *     shift: ?AttendanceShift,
     *     scheduled_start_at: ?DateTimeImmutable,
     *     scheduled_end_at: ?DateTimeImmutable
     * }
     */
    public function resolveForUser(User $user, ?DateTimeImmutable $at = null): array
    {
        /** @var Tenant $tenant */
        $tenant = $this->tenantContext->current();
        $base = $this->emptyResolution();
        if ($user->account_status !== 'active') {
            return $this->withReason($base, 'account_not_active');
        }
        if ($user->email_verified_at === null) {
            return $this->withReason($base, 'email_not_verified');
        }

        $link = $this->employeeUserLinks->currentForUser($tenant, $user);
        if ($link === null) {
            return $this->withReason($base, 'employee_not_linked');
        }

        $employee = $link->employee;
        if ($employee === null || $employee->trashed()) {
            return $this->withReason($base, 'employee_not_active');
        }
        $base['employee'] = $employee;
        if ($employee->status !== 'active') {
            return $this->withReason($base, 'employee_not_active');
        }

        $instant = ($at ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
        $windowStart = Carbon::instance($instant)->subDay()->toDateString();
        $windowEnd = Carbon::instance($instant)->addDay()->toDateString();
        $defaultConfiguration = $this->defaultConfigurations->forInstant($instant);
        $assignments = EmployeeAssignment::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereDate('effective_from', '<=', $windowEnd)
            ->where(fn ($query) => $query->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $windowStart))
            ->orderBy('effective_from')
            ->get();

        $effectiveAssignments = [];
        foreach ($assignments as $assignment) {
            $location = null;
            if ($assignment->work_location_id !== null) {
                $location = WorkLocation::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->where('is_active', true)
                    ->with('attendanceSettings')
                    ->find($assignment->work_location_id);
                $timezone = $location?->attendanceSettings?->timezone;
                if ($location === null || $timezone === null
                    || ! $this->timeResolver->isValidIanaTimezone($timezone)) {
                    continue;
                }
            } elseif ($defaultConfiguration !== null) {
                $timezone = $defaultConfiguration->company_timezone;
            } else {
                continue;
            }

            $localDate = $instant->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
            if ($this->dateIsWithin($assignment, $localDate)) {
                $effectiveAssignments[] = [$assignment, $location, $timezone, $localDate];
            }
        }

        if (count($effectiveAssignments) !== 1) {
            return $this->withReason(
                $base,
                $effectiveAssignments === [] ? 'hr_assignment_not_found' : 'ambiguous_hr_assignment',
            );
        }

        [$hrAssignment, $location, $timezone, $workDate] = $effectiveAssignments[0];
        $usingDefaultLocation = $location === null;
        if ($usingDefaultLocation) {
            $location = $defaultConfiguration?->workLocation;
            if ($location === null || ! $location->is_active) {
                return $this->withReason($base, 'default_configuration_not_found');
            }
            $timezone = $defaultConfiguration->company_timezone;
        }
        $base['employee_assignment'] = $hrAssignment;
        $base['work_location'] = $location;
        $defaultConfigurationUsed = $usingDefaultLocation ? $defaultConfiguration : null;
        $base['timezone'] = $timezone;
        $base['work_date'] = $workDate;

        if ($link->effective_from !== null && $link->effective_from->toDateString() > $workDate) {
            return $this->withReason($base, 'employee_link_not_effective');
        }
        if (Carbon::parse($employee->join_date)->toDateString() > $workDate) {
            return $this->withReason($base, 'employee_not_joined');
        }

        $scheduleAssignments = EmployeeScheduleAssignment::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('employee_id', $employee->getKey())
            ->whereDate('effective_from', '<=', $workDate)
            ->where(fn ($query) => $query->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $workDate))
            ->with('workSchedule')
            ->get();
        if ($scheduleAssignments->count() > 1) {
            return $this->withReason(
                $base,
                'ambiguous_schedule_assignment',
            );
        }

        $scheduleAssignment = $scheduleAssignments->first();
        if ($scheduleAssignment === null) {
            if ($defaultConfiguration === null) {
                return $this->withReason($base, 'schedule_assignment_not_found');
            }
            $schedule = $defaultConfiguration->workSchedule;
            $defaultConfigurationUsed = $defaultConfiguration;
        } else {
            $schedule = $scheduleAssignment->workSchedule;
        }
        $base['schedule_assignment'] = $scheduleAssignment;
        $base['default_configuration'] = $defaultConfigurationUsed;
        if ($schedule === null || ! $schedule->is_active) {
            return $this->withReason($base, 'schedule_inactive');
        }
        $base['work_schedule'] = $schedule;

        $dayOfWeek = Carbon::parse($workDate, $timezone)->isoWeekday();
        $base['day_of_week'] = $dayOfWeek;
        $scheduleDay = DB::table('attendance_work_schedule_days')
            ->where('tenant_id', $tenant->getKey())
            ->where('work_schedule_id', $schedule->getKey())
            ->where('day_of_week', $dayOfWeek)
            ->first();
        if ($scheduleDay === null) {
            return $this->withReason($base, 'schedule_day_not_configured');
        }
        if (! $scheduleDay->is_working_day) {
            return $this->withReason($base, 'non_working_day');
        }

        $shift = AttendanceShift::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('is_active', true)
            ->with('breaks')
            ->find($scheduleDay->shift_id);
        if ($shift === null) {
            return $this->withReason($base, 'shift_inactive');
        }

        $base['shift'] = $shift;
        if ($shift->kind === AttendanceShift::KIND_FIXED) {
            if ($shift->start_time === null || $shift->end_time === null) {
                return $this->withReason($base, 'shift_configuration_invalid');
            }

            $base['scheduled_start_at'] = $this->timeResolver->localDateTimeToUtc(
                $workDate,
                $shift->start_time,
                $timezone,
            );
            $endDate = $shift->ends_next_day
                ? Carbon::parse($workDate)->addDay()->toDateString()
                : $workDate;
            $base['scheduled_end_at'] = $this->timeResolver->localDateTimeToUtc(
                $endDate,
                $shift->end_time,
                $timezone,
            );
        }

        $base['eligible'] = true;

        return $base;
    }

    /**
     * @return array{
     *     eligible: bool,
     *     reason: ?string,
     *     employee: ?Employee,
     *     employee_assignment: ?EmployeeAssignment,
     *     work_location: ?WorkLocation,
     *     default_configuration: ?AttendanceDefaultConfiguration,
     *     timezone: ?string,
     *     work_date: ?string,
     *     schedule_assignment: ?EmployeeScheduleAssignment,
     *     work_schedule: ?AttendanceWorkSchedule,
     *     day_of_week: ?int,
     *     shift: ?AttendanceShift,
     *     scheduled_start_at: ?DateTimeImmutable,
     *     scheduled_end_at: ?DateTimeImmutable
     * }
     */
    private function emptyResolution(): array
    {
        return [
            'eligible' => false,
            'reason' => null,
            'employee' => null,
            'employee_assignment' => null,
            'work_location' => null,
            'default_configuration' => null,
            'timezone' => null,
            'work_date' => null,
            'schedule_assignment' => null,
            'work_schedule' => null,
            'day_of_week' => null,
            'shift' => null,
            'scheduled_start_at' => null,
            'scheduled_end_at' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $resolution
     * @return array<string, mixed>
     */
    private function withReason(array $resolution, string $reason): array
    {
        $resolution['reason'] = $reason;

        return $resolution;
    }

    private function dateIsWithin(EmployeeAssignment $assignment, string $date): bool
    {
        return $assignment->effective_from->toDateString() <= $date
            && ($assignment->effective_to === null || $assignment->effective_to->toDateString() >= $date);
    }
}
