<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AttendancePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'max_gps_accuracy_meters' => ['required', 'numeric', 'between:1,10000'],
            'capture_freshness_seconds' => ['required', 'integer', 'between:1,3600'],
            'early_clock_in_minutes' => ['required', 'integer', 'between:0,1440'],
            'late_clock_in_cutoff_minutes' => ['required', 'integer', 'between:0,1440'],
            'missing_clock_out_grace_minutes' => ['required', 'integer', 'between:0,1440'],
            'selfie_max_bytes' => ['required', 'integer', 'between:1024,5242880'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
