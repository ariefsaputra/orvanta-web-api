<?php

namespace Database\Factories;

use App\Models\OvertimeApprovalStep;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeApprovalStep>
 */
class OvertimeApprovalStepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'step_order' => 1,
            'status' => 'pending',
        ];
    }

    public function forRequest(OvertimeRequest $overtime, User $approver): static
    {
        return $this->state([
            'tenant_id' => $overtime->tenant_id,
            'overtime_request_id' => $overtime->getKey(),
            'approver_user_id' => $approver->getKey(),
        ]);
    }
}
