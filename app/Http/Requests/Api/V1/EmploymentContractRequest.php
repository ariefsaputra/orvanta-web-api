<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class EmploymentContractRequest extends FormRequest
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
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'contract_number' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:80', 'regex:#^[A-Za-z0-9._/-]+$#'],
            'contract_type' => [$this->isMethod('post') ? 'required' : 'sometimes', 'in:permanent,fixed_term,probation,internship,freelance'],
            'start_date' => [$this->isMethod('post') ? 'required' : 'sometimes', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'in:active,completed,terminated'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }
}
