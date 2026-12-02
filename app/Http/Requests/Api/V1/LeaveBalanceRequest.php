<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class LeaveBalanceRequest extends FormRequest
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
            'year' => ['required', 'integer', 'between:1,9999'],
            'allocated_days' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'tenant_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['year' => $this->route('year')]);
    }
}
