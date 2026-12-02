<?php

namespace App\Http\Requests\Api\V1;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->current()->getKey();

        return [
            'leave_type_id' => [
                'required',
                'uuid',
                Rule::exists('leave_types', 'id')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true),
            ],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:2000'],
            'tenant_id' => ['prohibited'],
            'employee_id' => ['prohibited'],
            'requested_by_user_id' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }
}
