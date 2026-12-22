<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\BrandColor;
use App\Enums\ConfirmationPolicy;
use App\Enums\ServiceMode;
use App\Models\Segment;
use App\Models\TenantSetting;
use App\Services\BusinessHoursRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTenantSettingsRequest extends FormRequest
{
    /**
     * Tenant ownership is never read from the payload; the tenant comes from the request context.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'business_name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'timezone' => ['sometimes', 'string', 'timezone:all', 'max:64'],
            'segment_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Segment::class, 'id')->where('active', true)],
            'whatsapp' => ['sometimes', 'nullable', 'string', 'max:32'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'state' => ['sometimes', 'nullable', 'string', 'size:2'],
            'locale' => ['sometimes', 'string', 'in:pt_BR,en'],
            'brand_color' => ['sometimes', Rule::enum(BrandColor::class)],
            'business_hours' => ['sometimes', 'nullable', 'array'],
            'service_modes' => ['sometimes', 'array', 'min:1', 'max:3'],
            'service_modes.*' => ['required', Rule::enum(ServiceMode::class), 'distinct'],
            'welcome_message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'confirmation_policy' => ['sometimes', Rule::enum(ConfirmationPolicy::class)],
            'settings' => ['sometimes', 'array'],
            'settings.currency' => ['sometimes', 'string', 'in:BRL'],
            'settings.date_format' => ['sometimes', 'string', 'in:d/m/Y,Y-m-d'],
            // Free time kept between two appointments of the same professional (travel between customers).
            'travel_buffer_minutes' => ['sometimes', 'integer', 'min:0', 'max:'.TenantSetting::MAX_TRAVEL_BUFFER_MINUTES, 'multiple_of:5'],
            // Shown on the public site: only an https address of Google itself, so the button never leads elsewhere.
            'google_review_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https', function (string $attribute, mixed $value, \Closure $fail): void {
                $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));

                if ($host !== '' && ! preg_match('/(^|\.)(google\.com(\.br)?|g\.page|goo\.gl)$/', $host)) {
                    $fail('Use o link de avaliação gerado pelo Google (google.com, g.page ou goo.gl).');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'google_review_url.url' => 'Informe o link completo, começando com https://.',
            'google_review_url.max' => 'O link pode ter até 500 caracteres.',
            'travel_buffer_minutes.max' => 'Use até 120 minutos de intervalo.',
            'travel_buffer_minutes.multiple_of' => 'Use intervalos de 5 em 5 minutos.',
        ];
    }

    /**
     * Opening hours need structural rules that a plain rule set cannot express.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hours = $this->input('business_hours');

            if (! is_array($hours)) {
                return;
            }

            foreach ((new BusinessHoursRules)->errors($hours) as $message) {
                $validator->errors()->add('business_hours', $message);
            }
        });
    }
}
