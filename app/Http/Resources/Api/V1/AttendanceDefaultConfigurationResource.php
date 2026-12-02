<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceDefaultConfigurationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'effective_from' => $this->effective_from->toDateString(),
            'company_timezone' => $this->company_timezone,
            'work_location' => (new WorkLocationResource($this->workLocation))->resolve($request),
            'work_schedule' => (new AttendanceWorkScheduleResource($this->workSchedule))->resolve($request),
            'created_at' => $this->created_at,
        ];
    }
}
