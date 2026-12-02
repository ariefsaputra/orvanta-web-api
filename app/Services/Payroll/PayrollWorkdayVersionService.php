<?php

namespace App\Services\Payroll;

use App\Models\AttendanceConfigurationEvent;
use App\Models\AttendanceWorkSchedule;
use App\Models\PayrollWorkdayVersion;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PayrollWorkdayVersionService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function history(User $actor, string $scheduleId, int $perPage): LengthAwarePaginator
    {
        $schedule = $this->schedule($scheduleId);
        Gate::forUser($actor)->authorize('viewAny', [PayrollWorkdayVersion::class, $schedule]);

        return PayrollWorkdayVersion::query()->where('tenant_id', $schedule->tenant_id)
            ->where('work_schedule_id', $schedule->id)->orderByDesc('effective_date')
            ->orderByDesc('revision')->paginate(min(max($perPage, 1), 100));
    }

    /** @param array{effective_date: string, days: list<array{day_of_week: int|string, is_working_day: bool|int|string}>} $input */
    public function create(User $actor, string $scheduleId, array $input): PayrollWorkdayVersion
    {
        return DB::transaction(function () use ($actor, $scheduleId, $input): PayrollWorkdayVersion {
            $tenantId = $this->tenantContext->current()->getKey();
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $membership = DB::table('tenant_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $user->getKey())->where('role', 'owner')
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($membership !== null && $user->isActive() && $user->hasVerifiedEmail(), 403);
            $schedule = $this->schedule($scheduleId, true);
            Gate::forUser($user)->authorize('create', [PayrollWorkdayVersion::class, $schedule]);
            $last = PayrollWorkdayVersion::query()->where('tenant_id', $tenantId)->where('work_schedule_id', $schedule->id)
                ->whereDate('effective_date', $input['effective_date'])->orderByDesc('revision')->lockForUpdate()->first();
            $days = collect($input['days'])->map(fn (array $day): array => [
                'day_of_week' => (int) $day['day_of_week'],
                'is_working_day' => (bool) $day['is_working_day'],
            ])->sortBy('day_of_week')->values()->all();
            $version = PayrollWorkdayVersion::query()->create([
                'tenant_id' => $tenantId, 'work_schedule_id' => $schedule->id,
                'effective_date' => $input['effective_date'], 'revision' => ($last?->revision ?? 0) + 1,
                'days' => $days, 'created_by_user_id' => $user->id,
            ]);
            AttendanceConfigurationEvent::query()->create([
                'tenant_id' => $tenantId, 'actor_user_id' => $user->id,
                'subject_type' => 'payroll_workday_version', 'subject_id' => $version->id,
                'event_type' => 'payroll_workday_recorded', 'changed_fields' => ['effective_date', 'days'],
                'occurred_at' => now('UTC'),
            ]);

            return $version;
        }, attempts: 3);
    }

    private function schedule(string $id, bool $lock = false): AttendanceWorkSchedule
    {
        $query = AttendanceWorkSchedule::query()->where('tenant_id', $this->tenantContext->current()->getKey());
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }
}
