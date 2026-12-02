<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeChangeEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeChangeEvent>
 */
class EmployeeChangeEventFactory extends Factory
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
            'actor_user_id' => null,
            'event_type' => 'updated',
            'changed_fields' => ['phone'],
            'context' => null,
            'created_at' => now(),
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
