<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\OperationalNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<OperationalNotification> */
class OperationalNotificationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recipient_role' => 'employee', 'event_type' => 'payslip_published',
            'subject_id' => (string) Str::uuid(), 'details' => [], 'email_status' => 'queued',
        ];
    }

    public function forEmployee(Employee $employee, User $recipient): static
    {
        return $this->state([
            'tenant_id' => $employee->tenant_id, 'employee_id' => $employee->id, 'recipient_user_id' => $recipient->id,
        ]);
    }
}
