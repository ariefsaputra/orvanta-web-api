<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeAssignmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'position_id' => ['sometimes', 'nullable', 'uuid'],
            'manager_employee_id' => ['sometimes', 'nullable', 'uuid'],
            'work_location_id' => ['sometimes', 'nullable', 'uuid'],
            'effective_from' => ['required', 'date'],
        ];
    }
}
