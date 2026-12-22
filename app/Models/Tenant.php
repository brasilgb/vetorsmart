<?php

namespace App\Models;

use App\Enums\ConfirmationPolicy;
use App\Enums\TenantRole;
use App\Enums\TenantStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property Segment|null $segment
 * @property string $slug
 * @property string|null $document
 * @property string|null $email
 * @property string|null $phone
 * @property int|null $segment_id
 * @property TenantStatus $status
 * @property bool $is_homolog
 * @property string $timezone
 * @property Carbon|null $erasure_notified_at
 * @property Carbon|null $data_erased_at
 * @property string|null $retained_document
 */
#[Fillable(['uuid', 'name', 'slug', 'document', 'email', 'phone', 'segment_id', 'status', 'timezone'])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    /**
     * Determine whether the tenant can be used.
     */
    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    /**
     * Whether this is a homologation company: test data kept in production for regression checks. Its site is never
     * indexable and it stays out of the commercial indicators. The internal mark decides it, never the name: the mark
     * is not fillable and is set only by the homolog:mark command.
     */
    public function isHomolog(): bool
    {
        return $this->is_homolog;
    }

    /**
     * Read a wall-clock value typed by the tenant's operators (in the tenant's timezone) and return the instant in UTC.
     */
    public function instantFromLocal(string $value, string $format = 'Y-m-d H:i'): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat($format, $value, $this->timezone)->utc();
    }

    /**
     * Local midnight of the given Y-m-d day, in the tenant's timezone.
     */
    public function startOfLocalDay(string $value): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
    }

    /**
     * Express a stored instant in the tenant's timezone, for display and for weekday/time checks.
     */
    public function toLocal(CarbonInterface $instant): CarbonImmutable
    {
        return CarbonImmutable::instance($instant)->setTimezone($this->timezone);
    }

    /**
     * @return BelongsTo<Segment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    /**
     * @return HasMany<TenantUser, $this>
     */
    public function owners(): HasMany
    {
        return $this->hasMany(TenantUser::class)->where('role', TenantRole::Owner);
    }

    /**
     * @return HasMany<TenantUser, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    /**
     * @return BelongsToMany<User, $this, TenantUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(TenantUser::class)
            ->withPivot(['id', 'role', 'status'])
            ->withTimestamps();
    }

    /**
     * @return HasOne<TenantSetting, $this>
     */
    public function settings(): HasOne
    {
        return $this->hasOne(TenantSetting::class);
    }

    /**
     * How the company confirms its appointments (see ConfirmationPolicy).
     */
    public function confirmationPolicy(): ConfirmationPolicy
    {
        return $this->settings->confirmation_policy ?? ConfirmationPolicy::CustomerConfirmation;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'is_homolog' => 'boolean',
            'erasure_notified_at' => 'datetime',
            'data_erased_at' => 'datetime',
        ];
    }
}
