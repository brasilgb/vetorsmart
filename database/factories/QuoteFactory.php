<?php

namespace Database\Factories;

use App\Enums\QuoteStatus;
use App\Models\Quote;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'service_request_id' => ServiceRequest::factory(),
            'number' => fake()->unique()->numberBetween(1, 999999),
            'status' => QuoteStatus::Draft,
            'subtotal_cents' => 50000,
            'discount_cents' => 0,
            'total_cents' => 50000,
            'valid_until' => now()->addDays(15)->toDateString(),
            'notes' => null,
        ];
    }
}
