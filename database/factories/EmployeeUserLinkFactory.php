<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeUserLink;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeUserLink>
 */
class EmployeeUserLinkFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'employee_id' => Employee::factory()->state(
                fn (array $attributes): array => ['tenant_id' => $attributes['tenant_id']],
            ),
            'user_id' => User::factory(),
            'effective_from' => today()->toDateString(),
            'created_by_user_id' => fn (array $attributes): int => (int) $attributes['user_id'],
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (EmployeeUserLink $link): void {
            $user = User::query()->findOrFail($link->user_id);
            $user->tenants()->syncWithoutDetaching([
                $link->tenant_id => ['role' => 'employee'],
            ]);
        });
    }
}
