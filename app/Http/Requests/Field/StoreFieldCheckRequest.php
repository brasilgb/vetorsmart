<?php

namespace App\Http\Requests\Field;

use App\Enums\FieldCheckOutcome;
use App\Enums\FieldCheckType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFieldCheckRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'client_uuid' => ['required', 'uuid'],
            'type' => ['required', Rule::enum(FieldCheckType::class)],
            'occurred_at' => ['required', 'date'],
            'sent_at' => ['required', 'date'],
            'outcome' => ['nullable', 'required_if:type,'.FieldCheckType::CheckOut->value, Rule::enum(FieldCheckOutcome::class)],
            // The history of the request keeps the note behind a short prefix, in 500 characters.
            'note' => ['nullable', 'string', 'max:450'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'accuracy_meters' => ['nullable', 'integer', 'min:0', 'max:4000000'],
        ];
    }

    /**
     * When it happened by the server's clock. The phone's clock may be wrong, but the time it measured between the tap
     * and the sending is not, so only that interval is used.
     */
    public function occurredAt(): CarbonImmutable
    {
        $tap = CarbonImmutable::parse($this->string('occurred_at')->value());
        $sent = CarbonImmutable::parse($this->string('sent_at')->value());

        return CarbonImmutable::now()->subSeconds((int) max(0, $tap->diffInSeconds($sent)));
    }
}
