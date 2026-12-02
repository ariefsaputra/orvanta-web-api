<?php

namespace Database\Factories;

use App\Models\Tenant;
use App\Models\WorkLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkLocation>
 */
class WorkLocationFactory extends Factory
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
            'code' => fake()->unique()->bothify('LOC-####'),
            'name' => fake()->city(),
            'address' => fake()->address(),
            'latitude' => null,
            'longitude' => null,
            'geofence_radius_meters' => null,
            'description' => fake()->optional()->sentence(),
            'is_active' => true,
        ];
    }

    public function forTenant(Tenant $tenant): static
    {
        return $this->state(fn (): array => ['tenant_id' => $tenant->id]);
    }
}
