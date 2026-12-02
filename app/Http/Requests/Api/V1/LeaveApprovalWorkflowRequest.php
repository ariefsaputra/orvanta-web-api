<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class LeaveApprovalWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'approver_user_ids' => ['required', 'array', 'min:1'],
            'approver_user_ids.*' => ['required', 'integer', 'distinct'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
