<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeAssignment>
 */
class EmployeeAssignmentFactory extends Factory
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
                ->whereKey($attributes['employee_id'])
                ->valueOrFail('tenant_id'),
            'department_id' => null,
            'position_id' => null,
            'manager_employee_id' => null,
            'work_location_id' => null,
            'effective_from' => today()->toDateString(),
            'effective_to' => null,
        ];
    }

    public function forEmployee(Employee $employee): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
        ]);
    }
}
