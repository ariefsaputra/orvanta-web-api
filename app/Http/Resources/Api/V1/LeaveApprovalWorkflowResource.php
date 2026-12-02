<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveApprovalWorkflowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'steps' => $this->resource->map(fn ($step): array => [
                'step_order' => (int) $step->step_order,
                'approver_user_id' => (int) $step->approver_user_id,
                'approver_name' => $step->approver->name,
            ])->values(),
        ];
    }
}
