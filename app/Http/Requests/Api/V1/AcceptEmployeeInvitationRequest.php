<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class AcceptEmployeeInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'invitation_token' => ['required', 'array:expires,token_version,signing_key_version,signature'],
            'invitation_token.expires' => ['required', 'integer', 'min:1'],
            'invitation_token.token_version' => ['required', 'integer', 'min:1'],
            'invitation_token.signing_key_version' => ['required', 'integer', 'min:1', 'max:255'],
            'invitation_token.signature' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }

    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (array_diff(array_keys($this->all()), ['invitation_token']) !== []) {
                $validator->errors()->add('request', 'Unexpected request fields are not allowed.');
            }
        });
    }
}
