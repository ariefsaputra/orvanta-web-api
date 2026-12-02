<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AttendanceShiftBreak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'kind' => $this->kind,
            'start_time' => $this->timeValue($this->start_time),
            'end_time' => $this->timeValue($this->end_time),
            'ends_next_day' => $this->ends_next_day,
            'earliest_start_time' => $this->timeValue($this->earliest_start_time),
            'latest_start_time' => $this->timeValue($this->latest_start_time),
            'core_start_time' => $this->timeValue($this->core_start_time),
            'core_end_time' => $this->timeValue($this->core_end_time),
            'required_work_minutes' => $this->required_work_minutes,
            'late_grace_minutes' => $this->late_grace_minutes,
            'early_departure_grace_minutes' => $this->early_departure_grace_minutes,
            'is_active' => (bool) $this->is_active,
            'breaks' => $this->whenLoaded('breaks', fn () => $this->breaks->map(
                fn (AttendanceShiftBreak $break): array => [
                    'id' => $break->id,
                    'start_offset_minutes' => $break->start_offset_minutes,
                    'end_offset_minutes' => $break->end_offset_minutes,
                    'is_paid' => $break->is_paid,
                    'sort_order' => $break->sort_order,
                ],
            )->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function timeValue(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 5);
    }
}
