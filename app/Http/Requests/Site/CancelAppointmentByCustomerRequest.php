<?php

namespace App\Http\Requests\Site;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cancellation of an appointment by its customer, from the signed link. The appointment comes from the signed address,
 * never from this payload; the reason is optional and kept as plain text.
 */
class CancelAppointmentByCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.max' => 'Escreva o motivo em até 300 caracteres.',
        ];
    }
}
