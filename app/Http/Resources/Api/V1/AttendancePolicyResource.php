<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendancePolicyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'max_gps_accuracy_meters' => (float) $this->max_gps_accuracy_meters,
            'capture_freshness_seconds' => $this->capture_freshness_seconds,
            'early_clock_in_minutes' => $this->early_clock_in_minutes,
            'late_clock_in_cutoff_minutes' => $this->late_clock_in_cutoff_minutes,
            'missing_clock_out_grace_minutes' => $this->missing_clock_out_grace_minutes,
            'selfie_max_bytes' => $this->selfie_max_bytes,
        ];
    }
}
