<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceDefaultConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'work_location_id' => ['required', 'uuid'],
            'work_schedule_id' => ['required', 'uuid'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
