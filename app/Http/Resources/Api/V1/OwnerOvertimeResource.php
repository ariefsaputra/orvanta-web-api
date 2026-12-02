<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;

class OwnerOvertimeResource extends OvertimeResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        $data['employee_id'] = $this->employee_id;
        if ($request->isMethod('GET')) {
            $data['employee'] = [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'name' => $this->employee->display_name ?: trim($this->employee->first_name.' '.$this->employee->last_name),
            ];
        }
        $data['created_by_user_id'] = (int) $this->created_by_user_id;
        $data['approval_steps'] = $this->approvalSteps->map(fn ($step): array => [
            'step_order' => $step->step_order,
            'status' => $step->status,
            'decision_reason' => $step->decision_reason,
            'decided_at' => $step->decided_at,
            'approver_user_id' => $step->approver_user_id,
        ])->values();

        return $data;
    }
}
