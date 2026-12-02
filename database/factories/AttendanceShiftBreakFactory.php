<?php

namespace Database\Factories;

use App\Models\AttendanceShift;
use App\Models\AttendanceShiftBreak;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceShiftBreak>
 */
class AttendanceShiftBreakFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shift_id' => AttendanceShift::factory(),
            'tenant_id' => fn (array $attributes): string => AttendanceShift::query()
                ->whereKey($attributes['shift_id'])
                ->valueOrFail('tenant_id'),
            'start_offset_minutes' => 240,
            'end_offset_minutes' => 270,
            'is_paid' => false,
            'sort_order' => 1,
        ];
    }

    public function forShift(AttendanceShift $shift): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $shift->tenant_id,
            'shift_id' => $shift->getKey(),
        ]);
    }
}
