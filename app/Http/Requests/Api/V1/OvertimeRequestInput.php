<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class OvertimeRequestInput extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_id' => $this->is('api/v1/overtime/me/*') ? ['prohibited'] : ['required', 'uuid'],
            'planned_start_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'planned_end_at' => ['required', 'date_format:Y-m-d\TH:i:sP', 'after:planned_start_at'],
            'reason' => ['required', 'string', 'max:2000'],
            'tenant_id' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }
}
