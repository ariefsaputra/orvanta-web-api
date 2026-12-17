<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ClockCommandRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_meters' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'captured_at' => [
                'required',
                'date',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/i',
            ],
            'device_id' => ['nullable', 'string', 'max:128'],
            'is_mock_location' => ['nullable', 'boolean'],
            'outside_geofence_reason' => ['nullable', 'string', 'max:1000'],
            'selfie' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:5120'],
            'tenant_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'attendance_record_id' => ['prohibited'],
            'occurrence_id' => ['prohibited'],
            'work_date' => ['prohibited'],
            'work_location_id' => ['prohibited'],
            'shift_id' => ['prohibited'],
            'clocked_at' => ['prohibited'],
            'clocked_in_at' => ['prohibited'],
            'clocked_out_at' => ['prohibited'],
            'worked_minutes' => ['prohibited'],
            'distance_meters' => ['prohibited'],
            'inside_geofence' => ['prohibited'],
            'late_minutes' => ['prohibited'],
            'early_departure_minutes' => ['prohibited'],
        ];
    }
}
