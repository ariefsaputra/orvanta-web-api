<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeSalary;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeSalary> */
class EmployeeSalaryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'effective_date' => today()->toDateString(),
            'revision' => 1,
            'monthly_amount' => '5000000.00',
        ];
    }

    public function forEmployee(Employee $employee, User $owner): static
    {
        return $this->state([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'created_by_user_id' => $owner->id,
        ]);
    }
}
