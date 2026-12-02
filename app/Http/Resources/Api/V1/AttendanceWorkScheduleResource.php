<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceWorkScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $days = collect($this->resource->getRelation('scheduleDays') ?? []);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'is_active' => (bool) $this->is_active,
            'days' => $days->map(fn (object $day): array => [
                'day_of_week' => (int) $day->day_of_week,
                'is_working_day' => (bool) $day->is_working_day,
                'shift_id' => $day->shift_id,
            ])->values(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
