<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeInvitation>
 */
class EmployeeInvitationFactory extends Factory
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
            'invited_by_user_id' => User::factory(),
            'recipient_email_hmac' => hash_hmac('sha256', fake()->safeEmail(), str_repeat('d', 64)),
            'digest_key_version' => 1,
            'signing_key_version' => 1,
            'status' => EmployeeInvitation::STATUS_PENDING,
            'token_version' => 1,
            'expires_at' => now()->addHours(72),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (EmployeeInvitation $invitation): void {
            $inviter = User::query()->findOrFail($invitation->invited_by_user_id);
            $inviter->tenants()->syncWithoutDetaching([
                $invitation->tenant_id => ['role' => 'owner'],
            ]);
        });
    }
}
