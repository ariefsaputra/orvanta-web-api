<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class PayslipDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $amount = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?\z/', 'not_regex:/\A0(?:\.0{1,2})?\z/'];

        return [
            'employee_id' => $creating ? ['required', 'uuid'] : ['prohibited'],
            'period' => $creating ? ['required', 'date_format:Y-m', 'regex:/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/'] : ['prohibited'],
            'expected_version' => $creating ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'employment_end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'allowances' => ['present', 'array', 'list', 'max:50'],
            'allowances.*' => ['required', 'array:name,amount'],
            'allowances.*.name' => ['required', 'string', 'max:200'],
            'allowances.*.amount' => $amount,
            'deductions' => ['present', 'array', 'list', 'max:50'],
            'deductions.*' => ['required', 'array:name,amount'],
            'deductions.*.name' => ['required', 'string', 'max:200'],
            'deductions.*.amount' => $amount,
            'tenant_id' => ['prohibited'],
            'status' => ['prohibited'],
            'base_amount' => ['prohibited'],
            'gross_amount' => ['prohibited'],
            'net_amount' => ['prohibited'],
            'deduction_amount' => ['prohibited'],
            'source_snapshot' => ['prohibited'],
            'employee_snapshot' => ['prohibited'],
        ];
    }
}
