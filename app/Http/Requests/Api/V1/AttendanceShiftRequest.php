<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceShiftRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'max:50', 'regex:#^[A-Za-z0-9._/-]+$#'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'kind' => [$creating ? 'required' : 'sometimes', 'in:fixed,flexible'],
            'start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'ends_next_day' => ['sometimes', 'nullable', 'boolean'],
            'earliest_start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'latest_start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'core_start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'core_end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'required_work_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,1440'],
            'late_grace_minutes' => ['sometimes', 'integer', 'between:0,240'],
            'early_departure_grace_minutes' => ['sometimes', 'integer', 'between:0,240'],
            'is_active' => ['sometimes', 'boolean'],
            'breaks' => [$creating ? 'present' : 'sometimes', 'array', 'max:10'],
            'breaks.*' => ['required', 'array:start_offset_minutes,end_offset_minutes,is_paid'],
            'breaks.*.start_offset_minutes' => ['required', 'integer', 'between:0,2879'],
            'breaks.*.end_offset_minutes' => ['required', 'integer', 'between:1,2880'],
            'breaks.*.is_paid' => ['required', 'boolean'],
            'tenant_id' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }
}
