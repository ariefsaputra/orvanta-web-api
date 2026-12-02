<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OwnerAttendanceReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee' => [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'name' => $this->employee->display_name ?: trim($this->employee->first_name.' '.$this->employee->last_name),
            ],
            'work_date' => $this->work_date->toDateString(),
            'timezone' => $this->timezone,
            'status' => $this->status,
            'clocked_in_at' => $this->clocked_in_at?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'clocked_out_at' => $this->clocked_out_at?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'arrival_status' => $this->arrival_status,
            'departure_status' => $this->departure_status,
            'core_hours_covered' => $this->core_hours_covered,
            'late_minutes' => $this->late_minutes,
            'early_departure_minutes' => $this->early_departure_minutes,
            'worked_minutes' => $this->worked_minutes,
            'unpaid_break_minutes' => $this->unpaid_break_minutes,
            'work_location' => ['id' => $this->workLocation?->id, 'name' => $this->workLocation?->name],
            'shift' => ['id' => $this->shift?->id, 'code' => $this->shift?->code, 'name' => $this->shift?->name],
        ];
    }
}
