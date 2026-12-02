<?php

namespace App\Http\Requests\Api\V1;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $tenantId = app(TenantContext::class)->current()->getKey();
        $uniqueCode = Rule::unique('leave_types', 'code')->where('tenant_id', $tenantId);

        if (! $creating) {
            $uniqueCode->ignore($this->route('leaveType'), 'id');
        }

        return [
            'code' => [
                $creating ? 'required' : 'sometimes',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9._-]+$/',
                $uniqueCode,
            ],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'tracks_balance' => ['sometimes', 'boolean'],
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
