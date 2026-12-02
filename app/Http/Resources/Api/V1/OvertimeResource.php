<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OvertimeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pending = $this->status === 'pending'
            ? $this->approvalSteps->first(fn ($step): bool => $step->status === 'pending')
            : null;

        return [
            'id' => $this->id,
            'source' => $this->source,
            'planned_start_at' => $this->planned_start_at?->utc()->toISOString(),
            'planned_end_at' => $this->planned_end_at?->utc()->toISOString(),
            'reason' => $this->reason,
            'status' => $this->status,
            'current_approval_step' => $pending?->step_order,
            'approval_steps' => $this->approvalSteps->map(fn ($step): array => [
                'step_order' => $step->step_order,
                'status' => $step->status,
                'decision_reason' => $step->decision_reason,
                'decided_at' => $step->decided_at,
            ])->values(),
            'submitted_at' => $this->submitted_at,
            'completed_at' => $this->completed_at,
        ];
    }
}
