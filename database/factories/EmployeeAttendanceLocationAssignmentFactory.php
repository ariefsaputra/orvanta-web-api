<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeAttendanceLocationAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeAttendanceLocationAssignment>
 */
class EmployeeAttendanceLocationAssignmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'tenant_id' => fn (array $attributes): string => Employee::query()
                ->whereKey($attributes['employee_id'])->valueOrFail('tenant_id'),
            'work_location_id' => fn (array $attributes): string => WorkLocation::factory()
                ->forTenant(Tenant::query()->findOrFail($attributes['tenant_id']))->create()->id,
            'effective_from' => today()->toDateString(),
            'effective_to' => null,
            'created_by_user_id' => function (array $attributes): int {
                $actor = User::factory()->create();
                $actor->tenants()->attach($attributes['tenant_id'], ['role' => 'hr']);

                return $actor->id;
            },
        ];
    }
}
