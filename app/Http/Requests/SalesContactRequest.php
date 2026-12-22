<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SalesContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'company_name' => ['nullable', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:2000'],
            // Hidden field: only robots fill it in.
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Informe seu nome.',
            'email.required' => 'Informe seu e-mail.',
            'email.email' => 'Informe um e-mail válido.',
            'message.required' => 'Conte como podemos ajudar.',
            'message.max' => 'A mensagem pode ter até 2.000 caracteres.',
        ];
    }
}
