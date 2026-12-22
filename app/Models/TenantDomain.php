<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\DomainKind;
use App\Enums\DomainStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $last_checked_at
 * @property int $check_failures
 * @property string $hostname
 * @property DomainKind $kind
 * @property DomainStatus $status
 * @property string|null $verification_token
 * @property bool $is_primary
 * @property Carbon|null $retired_at
 */
#[Fillable(['tenant_id', 'hostname', 'kind', 'status', 'verification_token', 'is_primary', 'verified_at', 'last_checked_at', 'check_failures', 'retired_at'])]
class TenantDomain extends Model
{
    use BelongsToTenant;

    public function isServing(): bool
    {
        return $this->status === DomainStatus::Verified;
    }

    /**
     * A platform subdomain the company replaced. It only redirects to the current one and stays reserved for the company.
     */
    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DomainKind::class,
            'status' => DomainStatus::class,
            'is_primary' => 'boolean',
            'verified_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'check_failures' => 'integer',
            'retired_at' => 'datetime',
        ];
    }
}
