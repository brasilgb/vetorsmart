<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a quote: free text or a service of the company, quantity and unit price in cents.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $quote_id
 * @property int|null $service_id
 * @property string $description
 * @property string $quantity
 * @property int $unit_price_cents
 * @property int $total_cents
 * @property int $position
 */
#[Fillable(['tenant_id', 'quote_id', 'service_id', 'description', 'quantity', 'unit_price_cents', 'total_cents', 'position'])]
class QuoteItem extends Model
{
    use BelongsToTenant;

    /**
     * @return BelongsTo<Quote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_price_cents' => 'integer',
            'total_cents' => 'integer',
            'position' => 'integer',
        ];
    }
}
