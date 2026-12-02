<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRequest>
 */
class OvertimeRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source' => 'employee',
            'planned_start_at' => now()->utc()->addDay(),
            'planned_end_at' => now()->utc()->addDay()->addHour(),
            'reason' => 'Work outside scheduled hours',
            'status' => 'pending',
            'workflow_snapshot' => ['steps' => []],
            'submitted_at' => now(),
        ];
    }

    public function forEmployee(Employee $employee, User $creator): static
    {
        return $this->state([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->getKey(),
            'created_by_user_id' => $creator->getKey(),
        ]);
    }
}
