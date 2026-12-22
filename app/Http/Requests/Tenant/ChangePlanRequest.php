<?php

namespace App\Http\Requests\Tenant;

use App\Models\Plan;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The plan chosen in Minha Assinatura. Whether the change is possible now is decided by PlanChangeService.
 */
class ChangePlanRequest extends FormRequest
{
    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'plan_code' => ['required', 'string', Rule::exists(Plan::class, 'code')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'plan_code.*' => 'Escolha um plano válido.',
        ];
    }
}
