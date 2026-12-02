<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeAttendanceLocationAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'work_location_id' => ['required', 'uuid'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'tenant_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'department_id' => ['prohibited'],
            'position_id' => ['prohibited'],
            'manager_employee_id' => ['prohibited'],
        ];
    }
}
