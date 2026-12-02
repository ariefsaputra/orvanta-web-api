<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\Payslip;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payslip>
 */
class PayslipFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'period' => '2025-01-01',
            'status' => 'draft',
            'version' => 1,
            'employee_snapshot' => ['employee_number' => 'EMP-1', 'name' => 'Employee', 'company_name' => 'Company'],
            'source_snapshot' => ['total_workdays' => 23, 'paid_workdays' => 23, 'days' => []],
            'allowances' => [],
            'deductions' => [],
            'base_amount' => '5000000.00',
            'gross_amount' => '5000000.00',
            'deduction_amount' => '0.00',
            'net_amount' => '5000000.00',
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
