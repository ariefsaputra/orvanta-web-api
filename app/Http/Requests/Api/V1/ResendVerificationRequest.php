<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ResendVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge([
                'email' => Str::lower(trim((string) $this->input('email'))),
            ]);
        }

    }

    /**
     * Add the optional header only to validation data, not request input.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $data = $this->all();

        if ($this->headers->has('Idempotency-Key')) {
            $data['idempotency_key'] = $this->header('Idempotency-Key');
        }

        return $data;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'idempotency_key' => ['sometimes', 'string', 'min:1', 'max:255', 'regex:/\A[\x21-\x7E]+\z/'],
        ];
    }

    public function idempotencyKey(): ?string
    {
        return $this->headers->has('Idempotency-Key')
            ? $this->header('Idempotency-Key')
            : null;
    }
}
