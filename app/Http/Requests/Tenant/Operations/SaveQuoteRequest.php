<?php

namespace App\Http\Requests\Tenant\Operations;

use App\Services\Tenancy\TenantContext;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A quote as typed in the panel: lines with description, quantity ("1", "1,5") and unit price in reais ("1.250,00"),
 * a discount in reais, the last valid day and the conditions. Amounts become integer cents, never floats; services must
 * belong to the company of the session (checked again by QuoteService).
 */
class SaveQuoteRequest extends FormRequest
{
    public const int MAX_ITEMS = 50;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(TenantContext $context): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('tenant_id', $context->tenantId())],
            'items.*.description' => ['required', 'string', 'min:2', 'max:255'],
            'items.*.quantity' => ['required', 'string', 'max:12', 'regex:/^\d{1,7}([.,]\d{1,2})?$/'],
            'items.*.unit_price' => ['required', 'string', 'max:20'],
            'discount' => ['nullable', 'string', 'max:20'],
            'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:+1 year'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ((array) $this->input('items', []) as $index => $item) {
                    if (is_array($item) && is_string($item['unit_price'] ?? null) && Money::parse($item['unit_price']) === null) {
                        $validator->errors()->add("items.{$index}.unit_price", 'Informe o valor em reais, por exemplo 350,00.');
                    }

                    if (is_array($item) && is_string($item['quantity'] ?? null) && (Money::parse(str_replace('.', ',', $item['quantity'])) ?? 0) === 0) {
                        $validator->errors()->add("items.{$index}.quantity", 'A quantidade deve ser maior que zero.');
                    }
                }

                $discount = $this->input('discount');

                if (is_string($discount) && trim($discount) !== '' && Money::parse($discount) === null) {
                    $validator->errors()->add('discount', 'Informe o desconto em reais, por exemplo 50,00.');
                }
            },
        ];
    }

    /**
     * @return array{items: list<array{service_id: int|null, description: string, quantity: string, unit_price_cents: int}>, discount_cents: int, valid_until: string, notes: string|null}
     */
    public function quoteData(): array
    {
        $items = [];

        foreach ((array) $this->validated('items') as $item) {
            $items[] = [
                'service_id' => isset($item['service_id']) ? (int) $item['service_id'] : null,
                'description' => trim((string) $item['description']),
                'quantity' => str_replace(',', '.', (string) $item['quantity']),
                'unit_price_cents' => (int) Money::parse((string) $item['unit_price']),
            ];
        }

        $discount = $this->validated('discount');
        $notes = trim((string) $this->validated('notes'));

        return [
            'items' => $items,
            'discount_cents' => is_string($discount) && trim($discount) !== '' ? (int) Money::parse($discount) : 0,
            'valid_until' => (string) $this->validated('valid_until'),
            'notes' => $notes === '' ? null : $notes,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'items' => 'itens',
            'items.*.description' => 'descrição',
            'items.*.quantity' => 'quantidade',
            'items.*.unit_price' => 'valor unitário',
            'discount' => 'desconto',
            'valid_until' => 'validade',
            'notes' => 'condições',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Inclua ao menos um item na proposta.',
            'items.*.quantity.regex' => 'Use uma quantidade como 1, 2 ou 1,5.',
            'valid_until.after_or_equal' => 'A validade não pode ser uma data passada.',
            'valid_until.before_or_equal' => 'A validade pode ser de até um ano.',
        ];
    }
}
