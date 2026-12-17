<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class ReportSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('view-report-summary') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'reports.dashboard' => [
                'tenant_id' => ['prohibited'],
            ],
            'reports.employees.active' => [
                'tenant_id' => ['prohibited'],
            ],
            'reports.attendance.daily' => [
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
                'tenant_id' => ['prohibited'],
            ],
            'reports.attendance.monthly', 'reports.payslips' => [
                'month' => ['required', 'date_format:Y-m', 'regex:/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/'],
                'tenant_id' => ['prohibited'],
            ],
            'reports.leave' => [
                'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:9999-12-31', 'after_or_equal:from'],
                'tenant_id' => ['prohibited'],
            ],
            default => throw new \LogicException('Unknown report route.'),
        };
    }

    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->route()->getName() !== 'reports.leave'
                || $validator->errors()->has('from') || $validator->errors()->has('to')) {
                return;
            }
            if (Carbon::parse($this->input('from'), 'UTC')->diffInDays(Carbon::parse($this->input('to'), 'UTC')) > 365) {
                $validator->errors()->add('to', 'The leave report may cover at most 366 calendar days.');
            }
        });
    }
}
