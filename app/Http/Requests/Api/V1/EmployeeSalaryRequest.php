<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeSalaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'monthly_amount' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?\z/', 'not_regex:/\A0(?:\.0{1,2})?\z/'],
            'tenant_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'revision' => ['prohibited'],
            'currency' => ['prohibited'],
        ];
    }
}
