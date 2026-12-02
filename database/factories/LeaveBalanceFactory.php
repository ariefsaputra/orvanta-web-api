<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveBalance>
 */
class LeaveBalanceFactory extends Factory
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
            'employee_id' => fn (array $attributes): string => Employee::factory()
                ->create(['tenant_id' => $attributes['tenant_id']])->getKey(),
            'leave_type_id' => fn (array $attributes): string => LeaveType::factory()
                ->create(['tenant_id' => $attributes['tenant_id'], 'tracks_balance' => true])->getKey(),
            'year' => (int) now()->year,
            'allocated_days' => 12,
            'reserved_days' => 0,
            'used_days' => 0,
        ];
    }
}
