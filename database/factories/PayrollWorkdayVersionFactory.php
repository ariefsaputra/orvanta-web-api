<?php

namespace Database\Factories;

use App\Models\AttendanceWorkSchedule;
use App\Models\PayrollWorkdayVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollWorkdayVersion> */
class PayrollWorkdayVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'effective_date' => today()->toDateString(),
            'revision' => 1,
            'days' => array_map(fn (int $day): array => ['day_of_week' => $day, 'is_working_day' => $day <= 5], range(1, 7)),
        ];
    }

    public function forSchedule(AttendanceWorkSchedule $schedule, User $owner): static
    {
        return $this->state([
            'tenant_id' => $schedule->tenant_id,
            'work_schedule_id' => $schedule->id,
            'created_by_user_id' => $owner->id,
        ]);
    }
}
