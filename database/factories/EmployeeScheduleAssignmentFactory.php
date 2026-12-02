<?php

namespace Database\Factories;

use App\Models\AttendanceWorkSchedule;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeScheduleAssignment>
 */
class EmployeeScheduleAssignmentFactory extends Factory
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
            'employee_id' => Employee::factory()->state(
                fn (array $attributes): array => ['tenant_id' => $attributes['tenant_id']],
            ),
            'work_schedule_id' => AttendanceWorkSchedule::factory()->state(
                fn (array $attributes): array => ['tenant_id' => $attributes['tenant_id']],
            ),
            'effective_from' => today()->toDateString(),
            'effective_to' => null,
            'created_by_user_id' => null,
        ];
    }
}
