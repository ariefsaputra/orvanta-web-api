<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class PayrollWorkdayVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'effective_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'days' => ['required', 'array', 'size:7'],
            'days.*' => ['required', 'array:day_of_week,is_working_day'],
            'days.*.day_of_week' => ['required', 'integer', 'between:1,7', 'distinct'],
            'days.*.is_working_day' => ['required', 'boolean'],
            'tenant_id' => ['prohibited'],
            'work_schedule_id' => ['prohibited'],
            'created_by_user_id' => ['prohibited'],
            'revision' => ['prohibited'],
        ];
    }
}
