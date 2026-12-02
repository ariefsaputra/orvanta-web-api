<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReassignLeaveApproverRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'expected_approver_user_id' => ['required', 'integer', 'min:1'],
            'approver_user_id' => ['required', 'integer', 'min:1', 'different:expected_approver_user_id'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
