<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmploymentContract;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmploymentContract>
 */
class EmploymentContractFactory extends Factory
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
            'contract_number' => fake()->unique()->bothify('CTR-########'),
            'contract_type' => 'fixed_term',
            'start_date' => today()->toDateString(),
            'end_date' => today()->addYear()->toDateString(),
            'status' => 'active',
            'notes' => null,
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
