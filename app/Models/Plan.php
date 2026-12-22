<?php

namespace App\Models;

use App\Enums\BillingInterval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A commercial plan. Two are offered: Profissional, for one user, and Equipe, with users included and additional ones at
 * a monthly price each. A plan no longer offered (active = false) keeps only the contracts it already has. Amounts are in cents. Each billing cycle has its own total price (price_cents is the monthly
 * one). A cycle without price cannot be contracted. While prices_approved_at is empty the prices are provisional and
 * no charge is issued in the production environment.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int|null $price_cents
 * @property int|null $semiannual_price_cents
 * @property int|null $annual_price_cents
 * @property int $trial_days
 * @property int|null $included_users
 * @property int|null $extra_user_price_cents
 * @property int|null $ai_monthly_credits
 * @property int $promotional_discount_percent
 * @property Carbon|null $promotional_until
 * @property Carbon|null $prices_approved_at
 * @property bool $active
 */
#[Fillable(['name', 'description', 'price_cents', 'semiannual_price_cents', 'annual_price_cents', 'trial_days', 'included_users', 'extra_user_price_cents', 'ai_monthly_credits', 'promotional_discount_percent', 'promotional_until', 'active'])]
class Plan extends Model
{
    public const string PROFESSIONAL = 'profissional';

    public const string TEAM = 'equipe';

    public static function professional(): self
    {
        return self::query()->where('code', self::PROFESSIONAL)->firstOrFail();
    }

    public static function team(): self
    {
        return self::query()->where('code', self::TEAM)->firstOrFail();
    }

    /**
     * The plans open to new contracts, from the smallest to the largest.
     *
     * @return Collection<int, self>
     */
    public static function offered(): Collection
    {
        return self::query()->where('active', true)->orderByRaw('included_users is null')->orderBy('included_users')->get();
    }

    /**
     * The smallest plan for a number of active users.
     */
    public static function fitting(int $activeUsers): self
    {
        return $activeUsers <= 1 ? self::professional() : self::team();
    }

    /**
     * Whether users beyond the included ones can be contracted.
     */
    public function allowsExtraUsers(): bool
    {
        return $this->included_users !== null && $this->extra_user_price_cents !== null;
    }

    public function isPriced(): bool
    {
        return $this->priceFor(BillingInterval::Monthly) !== null;
    }

    /**
     * Total list price of one period of the cycle, or null when the cycle has no price.
     */
    public function priceFor(BillingInterval $interval): ?int
    {
        $price = match ($interval) {
            BillingInterval::Monthly => $this->price_cents,
            BillingInterval::Semiannual => $this->semiannual_price_cents,
            BillingInterval::Annual => $this->annual_price_cents,
        };

        return $price !== null && $price > 0 ? $price : null;
    }

    /**
     * Discount of the promotion for new contracts today (0 when there is none).
     */
    public function activePromotionPercent(): int
    {
        if ($this->promotional_discount_percent <= 0 || ($this->promotional_until !== null && now()->startOfDay()->gt($this->promotional_until))) {
            return 0;
        }

        return $this->promotional_discount_percent;
    }

    public function pricesApproved(): bool
    {
        return $this->prices_approved_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'promotional_until' => 'date',
            'prices_approved_at' => 'datetime',
        ];
    }
}
