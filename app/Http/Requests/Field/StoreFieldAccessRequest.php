<?php

namespace App\Http\Requests\Field;

use App\Concerns\PasswordValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Either an existing user of the company (user_id) or the e-mail and first password of a new login.
 */
class StoreFieldAccessRequest extends FormRequest
{
    use PasswordValidationRules;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('access_email'))) {
            $this->merge(['access_email' => Str::lower(trim($this->input('access_email')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->filled('user_id')) {
            return ['user_id' => ['required', 'integer']];
        }

        return [
            'access_email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => $this->passwordRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['access_email' => 'e-mail de acesso'];
    }
}
