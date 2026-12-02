<?php

namespace Database\Factories;

use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationOutbox;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeInvitationOutbox>
 */
class EmployeeInvitationOutboxFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'invitation_id' => EmployeeInvitation::factory(),
            'delivery_version' => 1,
            'delivery_kind' => EmployeeInvitation::DELIVERY_INITIAL,
            'status' => EmployeeInvitationOutbox::STATUS_PENDING,
            'available_at' => now(),
        ];
    }
}
