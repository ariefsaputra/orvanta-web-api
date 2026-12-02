<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceTodayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'occurrence' => $this->resource['occurrence'] === null
                ? null
                : (new AttendanceRecordResource($this->resource['occurrence']))->resolve($request),
            'candidate_work_date' => $this->resource['candidate_work_date'],
            'timezone' => $this->resource['timezone'],
            'can_clock_in' => $this->resource['can_clock_in'],
            'can_clock_out' => $this->resource['can_clock_out'],
            'reason' => $this->resource['reason'],
        ];
    }
}
