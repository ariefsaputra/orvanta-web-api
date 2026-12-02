<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pendingStep = $this->status === 'pending'
            ? $this->approvalSteps->first(fn ($step): bool => $step->status === 'pending')
            : null;

        return [
            'id' => $this->id,
            'leave_type' => [
                'id' => $this->leaveType->id,
                'code' => $this->leaveType->code,
                'name' => $this->leaveType->name,
            ],
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'reason' => $this->reason,
            'status' => $this->status,
            'current_approval_step' => $pendingStep?->step_order,
            'approval_steps' => $this->approvalSteps->map(fn ($step): array => [
                'step_order' => (int) $step->step_order,
                'status' => $step->status,
                'decision_reason' => $step->decision_reason,
                'decided_at' => $step->decided_at,
            ])->values(),
            'submitted_at' => $this->submitted_at,
            'completed_at' => $this->completed_at,
        ];
    }
}
