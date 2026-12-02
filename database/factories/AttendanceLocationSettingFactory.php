<?php

namespace Database\Factories;

use App\Models\AttendanceLocationSetting;
use App\Models\WorkLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceLocationSetting>
 */
class AttendanceLocationSettingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'work_location_id' => WorkLocation::factory(),
            'tenant_id' => fn (array $attributes): string => WorkLocation::query()
                ->whereKey($attributes['work_location_id'])
                ->valueOrFail('tenant_id'),
            'timezone' => 'Asia/Jakarta',
        ];
    }

    public function forWorkLocation(WorkLocation $workLocation): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $workLocation->tenant_id,
            'work_location_id' => $workLocation->getKey(),
        ]);
    }
}
