<?php

namespace App\Services\Payroll;

use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\EmployeeScheduleAssignment;
use App\Models\PayrollWorkdayVersion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PayslipCalculationService
{
    /**
     * The caller locks the employee row before invoking this method.
     *
     * @param  list<array{name: string, amount: string}>  $allowances
     * @param  list<array{name: string, amount: string}>  $deductions
     * @return array<string, mixed>
     */
    public function calculate(Employee $employee, string $period, ?string $endDate, array $allowances, array $deductions): array
    {
        $start = Carbon::createFromFormat('!Y-m-d', $period);
        $end = $start->copy()->endOfMonth()->startOfDay();
        $join = $employee->join_date->copy()->startOfDay();
        if (in_array($employee->status, ['resigned', 'terminated'], true) && $endDate === null) {
            throw ValidationException::withMessages(['employment_end_date' => 'An employment end date is required for a resigned or terminated employee.']);
        }
        $employmentEnd = $endDate === null ? $end->copy() : Carbon::createFromFormat('!Y-m-d', $endDate);
        if ($employmentEnd->lt($join)) {
            throw ValidationException::withMessages(['employment_end_date' => 'The employment end date cannot precede the join date.']);
        }
        $first = $join->greaterThan($start) ? $join->copy() : $start->copy();
        $last = $employmentEnd->lessThan($end) ? $employmentEnd->copy() : $end->copy();
        if ($first->greaterThan($last)) {
            throw ValidationException::withMessages(['period' => 'The employee has no employment days in this period.']);
        }

        $assignments = EmployeeScheduleAssignment::query()->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)->whereDate('effective_from', '<=', $last->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first->toDateString()))
            ->orderBy('effective_from')->lockForUpdate()->get();
        $scheduleIds = $assignments->pluck('work_schedule_id')->unique()->sort()->values()->all();
        AttendanceWorkSchedule::query()->where('tenant_id', $employee->tenant_id)->whereIn('id', $scheduleIds)
            ->orderBy('id')->lockForUpdate()->get();
        $versions = PayrollWorkdayVersion::query()->where('tenant_id', $employee->tenant_id)
            ->whereIn('work_schedule_id', $scheduleIds)->whereDate('effective_date', '<=', $last->toDateString())
            ->orderByDesc('effective_date')->orderByDesc('revision')->lockForUpdate()->get()->groupBy('work_schedule_id');
        $salaries = EmployeeSalary::query()->where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->whereDate('effective_date', '<=', $last->toDateString())->orderByDesc('effective_date')
            ->orderByDesc('revision')->lockForUpdate()->get();
        if ($this->salaryFor($salaries, $first) === null) {
            throw ValidationException::withMessages(['period' => 'Salary history must cover the first employment day in the period.']);
        }

        $firstSchedule = $this->scheduleFor($assignments, $versions, $first);
        $lastSchedule = $this->scheduleFor($assignments, $versions, $last);
        $weightedSalary = BigDecimal::zero();
        $totalWorkdays = 0;
        $paidWorkdays = 0;
        $daily = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $employed = $date->gte($first) && $date->lte($last);
            [$assignment, $version] = $date->lt($first) ? $firstSchedule
                : ($date->gt($last) ? $lastSchedule : $this->scheduleFor($assignments, $versions, $date));
            $weekday = collect($version->days)->first(fn (array $day): bool => (int) $day['day_of_week'] === $date->isoWeekday());
            if ($weekday === null || ! array_key_exists('is_working_day', $weekday)) {
                throw ValidationException::withMessages(['period' => 'The confirmed workday version is incomplete.']);
            }
            $working = (bool) $weekday['is_working_day'];
            $salary = $employed ? $this->salaryFor($salaries, $date) : null;
            if ($employed && $salary === null) {
                throw ValidationException::withMessages(['period' => 'Salary history is incomplete for the period.']);
            }
            if ($working) {
                $totalWorkdays++;
                if ($salary !== null) {
                    $paidWorkdays++;
                    $weightedSalary = $weightedSalary->plus($salary->monthly_amount);
                }
            }
            $daily[] = [
                'date' => $date->toDateString(), 'employed' => $employed, 'working' => $working,
                'schedule_assignment_id' => $assignment->id, 'workday_version_id' => $version->id,
                'salary_id' => $salary?->id, 'monthly_amount' => $salary?->monthly_amount,
            ];
        }
        if ($totalWorkdays === 0) {
            throw ValidationException::withMessages(['period' => 'The period must have at least one scheduled working day.']);
        }

        $base = $weightedSalary->dividedBy($totalWorkdays, 0, RoundingMode::HalfUp)->toScale(2);
        $gross = $base;
        foreach ($allowances as $line) {
            $gross = $gross->plus($line['amount']);
        }
        $deduction = BigDecimal::zero();
        foreach ($deductions as $line) {
            $deduction = $deduction->plus($line['amount']);
        }
        $net = $gross->minus($deduction);
        if ($net->isNegative()) {
            throw ValidationException::withMessages(['deductions' => 'Deductions cannot exceed gross pay.']);
        }
        foreach ([$base, $gross, $deduction, $net] as $amount) {
            if ($amount->isGreaterThan('9999999999999999.99')) {
                throw ValidationException::withMessages(['amount' => 'The calculated amount exceeds the supported financial range.']);
            }
        }

        return [
            'source_snapshot' => [
                'join_date' => $join->toDateString(), 'employment_end_date' => $endDate,
                'employee_status' => $employee->status, 'employment_first' => $first->toDateString(),
                'employment_last' => $last->toDateString(), 'total_workdays' => $totalWorkdays,
                'paid_workdays' => $paidWorkdays, 'days' => $daily,
            ],
            'base_amount' => (string) $base->toScale(2), 'gross_amount' => (string) $gross->toScale(2),
            'deduction_amount' => (string) $deduction->toScale(2), 'net_amount' => (string) $net->toScale(2),
        ];
    }

    /**
     * @param  Collection<int, EmployeeScheduleAssignment>  $assignments
     * @param  Collection<string, Collection<int, PayrollWorkdayVersion>>  $versions
     * @return array{EmployeeScheduleAssignment, PayrollWorkdayVersion}
     */
    private function scheduleFor(Collection $assignments, Collection $versions, Carbon $date): array
    {
        $matching = $assignments->filter(fn (EmployeeScheduleAssignment $assignment): bool => $assignment->effective_from->toDateString() <= $date->toDateString()
            && ($assignment->effective_to === null || $assignment->effective_to->toDateString() >= $date->toDateString()));
        if ($matching->count() !== 1) {
            throw ValidationException::withMessages(['period' => 'Exactly one schedule assignment is required for each employment day.']);
        }
        $assignment = $matching->first();
        $version = $versions->get($assignment->work_schedule_id, collect())
            ->first(fn (PayrollWorkdayVersion $item): bool => $item->effective_date->toDateString() <= $date->toDateString());
        if ($version === null) {
            throw ValidationException::withMessages(['period' => 'Confirmed payroll workday history is required for each employment day.']);
        }

        return [$assignment, $version];
    }

    /** @param Collection<int, EmployeeSalary> $salaries */
    private function salaryFor(Collection $salaries, Carbon $date): ?EmployeeSalary
    {
        return $salaries->first(fn (EmployeeSalary $salary): bool => $salary->effective_date->toDateString() <= $date->toDateString());
    }
}
