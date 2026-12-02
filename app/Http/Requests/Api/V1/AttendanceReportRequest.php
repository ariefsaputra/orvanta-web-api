<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class AttendanceReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:9999-12-31', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'uuid'],
            'work_location_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', 'in:scheduled,clocked_in,completed,absent,missing_clock_out'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'tenant_id' => ['prohibited'],
        ];
    }

    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('from') || $validator->errors()->has('to')) {
                return;
            }
            if (Carbon::parse($this->input('from'), 'UTC')->diffInDays(Carbon::parse($this->input('to'), 'UTC')) > 92) {
                $validator->errors()->add('to', 'The attendance report may cover at most 93 calendar days.');
            }
        });
    }
}
