<?php

namespace App\Services\Attendance;

use App\Models\AttendanceShift;
use DateTimeImmutable;
use Illuminate\Support\Carbon;

class AttendanceCalculationService
{
    public function __construct(private readonly ScheduleTimeResolver $timeResolver) {}

    /**
     * @return array{status: string, late_minutes: int}
     */
    public function arrival(
        AttendanceShift $shift,
        string $workDate,
        string $timezone,
        ?DateTimeImmutable $scheduledStart,
        DateTimeImmutable $clockedInAt,
    ): array {
        $threshold = $scheduledStart;
        if ($shift->kind === AttendanceShift::KIND_FLEXIBLE && $shift->latest_start_time !== null) {
            $threshold = $this->timeResolver->localDateTimeToUtc(
                $workDate,
                (string) $shift->latest_start_time,
                $timezone,
            );
        }

        $deadline = $threshold?->modify('+'.(int) $shift->late_grace_minutes.' minutes');
        $lateSeconds = $deadline === null
            ? 0
            : max(0, $clockedInAt->getTimestamp() - $deadline->getTimestamp());

        return [
            'status' => $lateSeconds > 0 ? 'late' : 'on_time',
            'late_minutes' => (int) ceil($lateSeconds / 60),
        ];
    }

    /**
     * @param  array<int, array{start_offset_minutes: int, end_offset_minutes: int, is_paid: bool}>  $breaks
     * @return array{
     *     status: string,
     *     early_departure_minutes: int,
     *     worked_minutes: int,
     *     unpaid_break_minutes: int,
     *     core_hours_covered: ?bool,
     *     closure_at: DateTimeImmutable
     * }
     */
    public function departure(
        AttendanceShift $shift,
        ?DateTimeImmutable $scheduledEnd,
        ?DateTimeImmutable $scheduledStart,
        DateTimeImmutable $clockedInAt,
        DateTimeImmutable $clockedOutAt,
        array $breaks,
        string $shiftKind,
        string $workDate,
        string $timezone,
        int $missingClockOutGraceMinutes,
    ): array {
        $anchor = $shiftKind === AttendanceShift::KIND_FLEXIBLE
            ? $clockedInAt
            : ($scheduledStart ?? $clockedInAt);
        $plannedUnpaidMinutes = 0;
        $unpaidBreakSeconds = 0;

        foreach ($breaks as $break) {
            if ($break['is_paid']) {
                continue;
            }

            $plannedUnpaidMinutes += $break['end_offset_minutes'] - $break['start_offset_minutes'];
            $breakStart = $anchor->modify('+'.$break['start_offset_minutes'].' minutes');
            $breakEnd = $anchor->modify('+'.$break['end_offset_minutes'].' minutes');
            $overlapStart = max($clockedInAt->getTimestamp(), $breakStart->getTimestamp());
            $overlapEnd = min($clockedOutAt->getTimestamp(), $breakEnd->getTimestamp());
            $unpaidBreakSeconds += max(0, $overlapEnd - $overlapStart);
        }

        $targetEnd = $shiftKind === AttendanceShift::KIND_FLEXIBLE
            ? $clockedInAt->modify('+'.((int) $shift->required_work_minutes + $plannedUnpaidMinutes).' minutes')
            : $scheduledEnd;
        $coreHoursCovered = null;
        if ($shiftKind === AttendanceShift::KIND_FLEXIBLE
            && $shift->core_start_time !== null
            && $shift->core_end_time !== null) {
            $coreStart = $this->timeResolver->localDateTimeToUtc(
                $workDate,
                (string) $shift->core_start_time,
                $timezone,
            );
            $coreEndDate = $shift->core_end_time <= $shift->core_start_time
                ? Carbon::parse($workDate)->addDay()->toDateString()
                : $workDate;
            $coreEnd = $this->timeResolver->localDateTimeToUtc(
                $coreEndDate,
                (string) $shift->core_end_time,
                $timezone,
            );
            $coreHoursCovered = $clockedInAt->getTimestamp() <= $coreStart->getTimestamp()
                && $clockedOutAt->getTimestamp() >= $coreEnd->getTimestamp();
        }
        $graceDeadline = $targetEnd?->modify('-'.(int) $shift->early_departure_grace_minutes.' minutes');
        $earlySeconds = $graceDeadline === null
            ? 0
            : max(0, $graceDeadline->getTimestamp() - $clockedOutAt->getTimestamp());
        $elapsedSeconds = max(0, $clockedOutAt->getTimestamp() - $clockedInAt->getTimestamp());
        $closureAt = ($targetEnd ?? $clockedOutAt)->modify('+'.$missingClockOutGraceMinutes.' minutes');

        return [
            'status' => $earlySeconds > 0 ? 'early' : 'on_time',
            'early_departure_minutes' => (int) ceil($earlySeconds / 60),
            'worked_minutes' => max(0, (int) floor($elapsedSeconds / 60) - (int) floor($unpaidBreakSeconds / 60)),
            'unpaid_break_minutes' => (int) floor($unpaidBreakSeconds / 60),
            'core_hours_covered' => $coreHoursCovered,
            'closure_at' => $closureAt,
        ];
    }

    /**
     * @param  array<int, array{start_offset_minutes: int, end_offset_minutes: int, is_paid: bool}>  $breaks
     * @return array<string, mixed>
     */
    public function snapshot(
        AttendanceShift $shift,
        array $breaks,
        array $policy,
    ): array {
        return [
            'shift' => [
                'kind' => $shift->kind,
                'start_time' => $shift->start_time,
                'end_time' => $shift->end_time,
                'ends_next_day' => (bool) $shift->ends_next_day,
                'earliest_start_time' => $shift->earliest_start_time,
                'latest_start_time' => $shift->latest_start_time,
                'core_start_time' => $shift->core_start_time,
                'core_end_time' => $shift->core_end_time,
                'required_work_minutes' => $shift->required_work_minutes,
                'late_grace_minutes' => (int) $shift->late_grace_minutes,
                'early_departure_grace_minutes' => (int) $shift->early_departure_grace_minutes,
            ],
            'breaks' => $breaks,
            'policy' => $policy,
        ];
    }
}
