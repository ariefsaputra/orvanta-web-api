<?php

namespace Database\Factories;

use App\Models\AttendancePolicy;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendancePolicy>
 */
class AttendancePolicyFactory extends Factory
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
            'max_gps_accuracy_meters' => 50,
            'capture_freshness_seconds' => 120,
            'early_clock_in_minutes' => 60,
            'late_clock_in_cutoff_minutes' => 240,
            'missing_clock_out_grace_minutes' => 120,
            'selfie_max_bytes' => 5242880,
        ];
    }
}
