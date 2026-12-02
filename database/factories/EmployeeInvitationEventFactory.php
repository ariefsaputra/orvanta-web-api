<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\EmployeeInvitationEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeInvitationEvent>
 */
class EmployeeInvitationEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'employee_id' => Employee::factory(),
            'invitation_id' => EmployeeInvitation::factory(),
            'event_type' => 'invitation_created',
            'occurred_at' => now(),
        ];
    }
}
