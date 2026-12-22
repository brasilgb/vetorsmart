<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\TenantRole;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\OutgoingMail;
use Illuminate\Database\Eloquent\Builder;

/**
 * What waits for a confirmed e-mail address. Registration and the panel are always open; two things are not:
 *
 * - e-mails in the company's name to its customers need an owner with a confirmed address. Accounts that existed before
 *   this rule (users.email_verification_legacy_at) keep sending, until they change their address;
 * - contracting a plan or buying credits needs the confirmed address of the owner who does it, except in a company that
 *   has already paid, so nobody is kept from renewing.
 *
 * Without SMTP nobody could receive the link, so nothing is required.
 */
final class EmailOwnership
{
    public function required(): bool
    {
        return OutgoingMail::smtpActive();
    }

    public function mayWriteToCustomers(Tenant|int $tenant): bool
    {
        return ! $this->required() || TenantUser::query()
            ->forTenant($tenant)
            ->where('role', TenantRole::Owner)
            ->where('status', MembershipStatus::Active)
            ->whereHas('user', fn (Builder $query) => $query->where(fn (Builder $user) => $user->whereNotNull('email_verified_at')->orWhereNotNull('email_verification_legacy_at')))
            ->exists();
    }

    public function mayContract(User $user, Subscription $subscription): bool
    {
        return ! $this->required() || $user->hasVerifiedEmail() || $subscription->current_period_end !== null;
    }

    /**
     * The reminder of the panel for this person, or null when there is nothing to tell. Only owners can solve it; the
     * rest of the team is told only while customer e-mails are paused.
     *
     * @return array{email: string|null, paused: bool}|null
     */
    public function reminderFor(User $user, int $tenantId, TenantRole $role): ?array
    {
        if (! $this->required() || ($role === TenantRole::Owner && $user->hasVerifiedEmail())) {
            return null;
        }

        $paused = ! $this->mayWriteToCustomers($tenantId);

        return match (true) {
            $role === TenantRole::Owner => ['email' => $user->email, 'paused' => $paused],
            $paused => ['email' => null, 'paused' => true],
            default => null,
        };
    }
}
