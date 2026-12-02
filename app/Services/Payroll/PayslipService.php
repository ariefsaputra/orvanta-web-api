<?php

namespace App\Services\Payroll;

use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Attendance\ScheduleTimeResolver;
use App\Services\Authentication\EmployeeUserLinkService;
use App\Services\OperationalNotificationService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayslipService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PayslipCalculationService $calculations,
        private readonly EmployeeUserLinkService $links,
        private readonly ScheduleTimeResolver $timeResolver,
        private readonly OperationalNotificationService $notifications,
    ) {}

    public function ownerList(User $actor, int $perPage): LengthAwarePaginator
    {
        Gate::forUser($actor)->authorize('listAny', Payslip::class);

        return $this->query()->orderByDesc('period')->orderBy('id')->paginate(min(max($perPage, 1), 100));
    }

    public function ownerShow(User $actor, string $id): Payslip
    {
        $payslip = $this->query()->findOrFail($id);
        $employee = $this->employee($payslip->employee_id);
        Gate::forUser($actor)->authorize('manage', [Payslip::class, $employee]);

        return $payslip;
    }

    public function employeeList(User $actor, int $perPage): LengthAwarePaginator
    {
        $tenant = $this->tenantContext->current();
        $link = $this->links->currentForUser($tenant, $actor);
        $timezone = $this->timezone();
        abort_unless($link !== null && $link->effective_from->toDateString() <= now($timezone)->toDateString(), 404);

        return $this->query()->where('employee_id', $link->employee_id)->where('status', 'published')
            ->orderByDesc('period')->orderBy('id')->paginate(min(max($perPage, 1), 100));
    }

    public function employeeShow(User $actor, string $id): Payslip
    {
        $payslip = $this->query()->where('status', 'published')->findOrFail($id);
        Gate::forUser($actor)->authorize('viewOwn', $payslip);

        return $payslip;
    }

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input): Payslip
    {
        return DB::transaction(function () use ($actor, $input): Payslip {
            $user = $this->lockOwner($actor);
            $employee = $this->employee($input['employee_id'], true);
            Gate::forUser($user)->authorize('manage', [Payslip::class, $employee]);
            $period = Carbon::createFromFormat('!Y-m', $input['period'])->startOfMonth()->toDateString();
            $this->assertPeriodAllowed($period);
            if ($this->query()->where('employee_id', $employee->id)->whereDate('period', $period)->lockForUpdate()->exists()) {
                abort(409, 'A payslip already exists for this employee and period.');
            }
            $allowances = array_values($input['allowances']);
            $deductions = array_values($input['deductions']);
            $end = $input['employment_end_date'] ?? null;
            $calculation = $this->calculations->calculate($employee, $period, $end, $allowances, $deductions);
            $payslip = Payslip::query()->create([
                'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'period' => $period,
                'employment_end_date' => $end, 'status' => 'draft', 'version' => 1,
                'employee_snapshot' => $this->employeeSnapshot($employee),
                'allowances' => $allowances, 'deductions' => $deductions,
                'created_by_user_id' => $user->id, ...$calculation,
            ]);
            $this->audit($employee, $user, $payslip, 'payslip_draft_created');

            return $payslip;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, string $id, array $input): Payslip
    {
        return DB::transaction(function () use ($actor, $id, $input): Payslip {
            [$user, $employee, $payslip] = $this->lockDraft($actor, $id, (int) $input['expected_version']);
            $this->assertPeriodAllowed($payslip->period->toDateString());
            $allowances = array_values($input['allowances']);
            $deductions = array_values($input['deductions']);
            $end = $input['employment_end_date'] ?? null;
            $calculation = $this->calculations->calculate($employee, $payslip->period->toDateString(), $end, $allowances, $deductions);
            $payslip->update([
                'employment_end_date' => $end, 'version' => $payslip->version + 1,
                'employee_snapshot' => $this->employeeSnapshot($employee),
                'allowances' => $allowances, 'deductions' => $deductions, ...$calculation,
            ]);
            $this->audit($employee, $user, $payslip, 'payslip_draft_updated');

            return $payslip;
        }, attempts: 3);
    }

    public function publish(User $actor, string $id, int $expectedVersion): Payslip
    {
        return DB::transaction(function () use ($actor, $id, $expectedVersion): Payslip {
            [$user, $employee, $payslip] = $this->lockDraft($actor, $id, $expectedVersion);
            $this->assertPeriodAllowed($payslip->period->toDateString());
            $calculation = $this->calculations->calculate(
                $employee, $payslip->period->toDateString(), $payslip->employment_end_date?->toDateString(),
                $payslip->allowances, $payslip->deductions,
            );
            if ($this->canonicalSnapshot($calculation['source_snapshot']) !== $this->canonicalSnapshot($payslip->source_snapshot)
                || $calculation['base_amount'] !== $payslip->base_amount
                || $calculation['gross_amount'] !== $payslip->gross_amount
                || $calculation['deduction_amount'] !== $payslip->deduction_amount
                || $calculation['net_amount'] !== $payslip->net_amount) {
                abort(409, 'Payroll source data changed. Recalculate and review the draft before publishing.');
            }
            $payslip->update([
                'status' => 'published', 'version' => $payslip->version + 1,
                'published_by_user_id' => $user->id, 'published_at' => now('UTC'),
            ]);
            $this->audit($employee, $user, $payslip, 'payslip_published');
            $this->notifications->forEmployee(
                $this->tenantContext->current(), $employee->id, 'payslip_published', $payslip->id,
                ['period' => $payslip->period->format('Y-m')],
            );

            return $payslip;
        }, attempts: 3);
    }

    public function auditDownload(User $actor, Payslip $payslip): void
    {
        $this->audit($this->employee($payslip->employee_id), $actor, $payslip, 'payslip_downloaded');
    }

    /** @return array{User, Employee, Payslip} */
    private function lockDraft(User $actor, string $id, int $expectedVersion): array
    {
        $user = $this->lockOwner($actor);
        $candidate = $this->query()->findOrFail($id);
        $employee = $this->employee($candidate->employee_id, true);
        Gate::forUser($user)->authorize('manage', [Payslip::class, $employee]);
        $payslip = $this->query()->where('employee_id', $employee->id)->lockForUpdate()->findOrFail($id);
        if ($payslip->status !== 'draft' || $payslip->version !== $expectedVersion) {
            abort(409, 'Payslip is not a draft or its version has changed.');
        }

        return [$user, $employee, $payslip];
    }

    private function lockOwner(User $actor): User
    {
        $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $membership = DB::table('tenant_memberships')->where('tenant_id', $this->tenantContext->current()->id)
            ->where('user_id', $user->id)->where('role', 'owner')->where('status', 'active')->lockForUpdate()->first();
        abort_unless($membership !== null && $user->isActive() && $user->hasVerifiedEmail(), 403);

        return $user;
    }

    private function employee(string $id, bool $lock = false): Employee
    {
        $query = Employee::withTrashed()->where('tenant_id', $this->tenantContext->current()->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    private function assertPeriodAllowed(string $period): void
    {
        if ($period > now($this->timezone())->startOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['period' => 'Future payroll periods are not allowed.']);
        }
    }

    private function timezone(): string
    {
        $profile = CompanyProfile::query()->where('tenant_id', $this->tenantContext->current()->id)->first();
        if ($profile === null || ! is_string($profile->timezone) || ! $this->timeResolver->isValidIanaTimezone($profile->timezone)) {
            throw ValidationException::withMessages(['timezone' => 'A valid company timezone is required for payroll.']);
        }

        return $profile->timezone;
    }

    /** @return array<string, string> */
    private function employeeSnapshot(Employee $employee): array
    {
        return [
            'employee_number' => $employee->employee_number,
            'name' => $employee->display_name ?: trim($employee->first_name.' '.$employee->last_name),
            'company_name' => $this->tenantContext->current()->name,
        ];
    }

    private function audit(Employee $employee, User $actor, Payslip $payslip, string $event): void
    {
        $employee->changeEvents()->create([
            'tenant_id' => $employee->tenant_id, 'actor_user_id' => $actor->id, 'event_type' => $event,
            'changed_fields' => ['payslip'], 'context' => [
                'payslip_id' => $payslip->id,
                'version' => $payslip->version,
                'employment_end_date' => $payslip->employment_end_date?->toDateString(),
            ],
        ]);
    }

    /** @param array<mixed> $value
     * @return array<mixed>
     */
    private function canonicalSnapshot(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalSnapshot($item);
            }
        }

        return $value;
    }

    private function query(): Builder
    {
        return Payslip::query()->where('tenant_id', $this->tenantContext->current()->id);
    }
}
