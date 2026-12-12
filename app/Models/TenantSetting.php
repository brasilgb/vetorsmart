<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\ConfirmationPolicy;
use App\Services\Websites\SegmentTheme;
use Database\Factories\TenantSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property array<string, mixed>|null $business_hours
 * @property string $business_name
 * @property string|null $description
 * @property string|null $whatsapp
 * @property string|null $address
 * @property string|null $city
 * @property string|null $state
 * @property string $locale
 * @property list<string>|null $service_modes
 * @property string|null $welcome_message
 * @property ConfirmationPolicy $confirmation_policy
 * @property array<string, mixed>|null $settings
 */
#[Fillable(['tenant_id', 'business_name', 'description', 'whatsapp', 'address', 'city', 'state', 'locale', 'service_modes', 'welcome_message', 'confirmation_policy', 'business_hours', 'brand_color', 'settings'])]
class TenantSetting extends Model
{
    public const string TRAVEL_BUFFER_SETTING = 'travel_buffer_minutes';

    public const int MAX_TRAVEL_BUFFER_MINUTES = 120;

    /** @use HasFactory<TenantSettingFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'service_modes' => 'array',
            'business_hours' => 'array',
            'confirmation_policy' => ConfirmationPolicy::class,
            'settings' => 'array',
        ];
    }

    /**
     * The company's "write a review" link on Google, when set (validated as a Google address when saved).
     */
    public function googleReviewUrl(): ?string
    {
        $url = ($this->settings ?? [])['google_review_url'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * Minutes kept free between two appointments of the same professional, for the travel between customers. Zero
     * means appointments may follow each other directly.
     */
    /**
     * The company's color, readable on white (4.5:1), for the pages its customers open: the quote and appointment links.
     */
    public function brandAccent(): string
    {
        return SegmentTheme::readable(SegmentTheme::hex($this->brand_color) ?? '#2563EB');
    }

    public function travelBufferMinutes(): int
    {
        return max(0, min(self::MAX_TRAVEL_BUFFER_MINUTES, (int) (($this->settings ?? [])[self::TRAVEL_BUFFER_SETTING] ?? 0)));
    }
}
