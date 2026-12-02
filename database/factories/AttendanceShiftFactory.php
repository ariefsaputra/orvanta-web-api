<?php

namespace Database\Factories;

use App\Models\AttendanceShift;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceShift>
 */
class AttendanceShiftFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'code' => fake()->unique()->bothify('SHIFT-####'),
            'name' => fake()->words(2, true),
            'kind' => AttendanceShift::KIND_FIXED,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'ends_next_day' => false,
            'earliest_start_time' => null,
            'latest_start_time' => null,
            'core_start_time' => null,
            'core_end_time' => null,
            'required_work_minutes' => null,
            'late_grace_minutes' => 5,
            'early_departure_grace_minutes' => 5,
            'is_active' => true,
        ];
    }

    public function forTenant(Tenant $tenant): static
    {
        return $this->state(fn (): array => ['tenant_id' => $tenant->getKey()]);
    }

    public function flexible(): static
    {
        return $this->state(fn (): array => [
            'kind' => AttendanceShift::KIND_FLEXIBLE,
            'start_time' => null,
            'end_time' => null,
            'ends_next_day' => null,
            'earliest_start_time' => '08:00:00',
            'latest_start_time' => '10:00:00',
            'core_start_time' => '10:00:00',
            'core_end_time' => '16:00:00',
            'required_work_minutes' => 480,
        ]);
    }
}
