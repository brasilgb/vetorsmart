<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\QuoteStatus;
use Database\Factories\QuoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A quote of a service request. Amounts are integer cents; the items are frozen once the quote is sent.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $service_request_id
 * @property int $number
 * @property QuoteStatus $status
 * @property int $subtotal_cents
 * @property int $discount_cents
 * @property int $total_cents
 * @property Carbon $valid_until
 * @property string|null $notes
 * @property Carbon|null $sent_at
 * @property int|null $sent_by_user_id
 * @property Carbon|null $decided_at
 * @property int|null $decided_by_user_id
 * @property string|null $decision_reason
 * @property string|null $decision_ip
 * @property int|null $created_by_user_id
 */
#[Fillable(['tenant_id', 'service_request_id', 'number', 'status', 'subtotal_cents', 'discount_cents', 'total_cents', 'valid_until', 'notes', 'created_by_user_id'])]
class Quote extends Model
{
    /** @use HasFactory<QuoteFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * @return BelongsTo<ServiceRequest, $this>
     */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /**
     * @return HasMany<QuoteItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /**
     * A sent quote whose last valid day (in the company's time zone) has passed.
     */
    public function isExpired(): bool
    {
        if ($this->status !== QuoteStatus::Sent) {
            return false;
        }

        $tenant = $this->tenant;
        $today = $tenant === null ? now()->toDateString() : $tenant->toLocal(now())->toDateString();

        return $this->valid_until->toDateString() < $today;
    }

    /**
     * Whether the customer can still approve or reject it.
     */
    public function awaitsCustomer(): bool
    {
        return $this->status === QuoteStatus::Sent && ! $this->isExpired();
    }

    /**
     * Status as shown, with expiry.
     *
     * @return array{key: string, label: string}
     */
    public function presentedStatus(): array
    {
        return $this->isExpired()
            ? ['key' => 'expired', 'label' => 'Vencida']
            : ['key' => $this->status->value, 'label' => $this->status->label()];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'subtotal_cents' => 'integer',
            'discount_cents' => 'integer',
            'total_cents' => 'integer',
            'valid_until' => 'date',
            'sent_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }
}
