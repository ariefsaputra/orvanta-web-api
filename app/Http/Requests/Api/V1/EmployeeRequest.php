<?php

namespace App\Http\Requests\Api\V1;

use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

class EmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return ! $this->isMethod('post')
            || ($this->user()?->can('create-employee') ?? false);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        $isHrCreation = $this->isMethod('post')
            && ! $this->user()->activeTenants()
                ->whereKey(app(TenantContext::class)->current()->getKey())
                ->wherePivot('role', 'owner')->exists();

        return [
            'employee_number' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:50', 'regex:#^[A-Za-z0-9._/-]+$#'],
            'first_name' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'gender' => ['sometimes', 'nullable', 'in:female,male,non_binary,prefer_not_to_say'],
            'address' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'join_date' => [$this->isMethod('post') ? 'required' : 'sometimes', 'date'],
            'department_id' => $isHrCreation ? ['prohibited'] : ['sometimes', 'nullable', 'uuid'],
            'position_id' => $isHrCreation ? ['prohibited'] : ['sometimes', 'nullable', 'uuid'],
            'manager_employee_id' => $isHrCreation ? ['prohibited'] : ['sometimes', 'nullable', 'uuid'],
            'work_location_id' => $isHrCreation ? ['prohibited'] : ['sometimes', 'nullable', 'uuid'],
            'effective_from' => $isHrCreation ? ['prohibited'] : ['sometimes', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('employee_number'))) {
            $this->merge(['employee_number' => strtoupper(trim($this->input('employee_number')))]);
        }

        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }
}
