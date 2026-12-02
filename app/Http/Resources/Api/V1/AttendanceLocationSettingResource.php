<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceLocationSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'work_location_id' => $this->work_location_id,
            'timezone' => $this->timezone,
            'updated_at' => $this->updated_at,
        ];
    }
}
