<?php

namespace App\Services\Field;

use App\Enums\MembershipStatus;
use App\Enums\TenantRole;
use App\Models\Professional;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TenantUserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who signs in to the field app as which professional. The login is a regular user of the company, so it takes a seat
 * of the plan like any other. Someone who already works in the panel (an owner who also visits customers) can be
 * linked with the same login, without taking another seat. Callers must already have checked permissions.
 */
class FieldAccess
{
    public function __construct(private TenantUserService $users, private AuditLogger $auditLogger) {}

    /**
     * The active professional this user is in the company, if any.
     */
    public function professionalFor(int $tenantId, User $user): ?Professional
    {
        return Professional::query()->forTenant($tenantId)->where('user_id', $user->getKey())->where('active', true)->first();
    }

    /**
     * Create a login that reaches only the field app and link it to the professional.
     *
     * @throws ValidationException
     */
    public function createLogin(Professional $professional, string $email, string $password, User $actor): void
    {
        DB::transaction(function () use ($professional, $email, $password, $actor): void {
            $professional = $this->lockUnlinked($professional);
            $membership = $this->users->create($professional->tenant, $professional->name, $email, $password, TenantRole::Field, $actor);

            $this->link($professional, $membership->user_id, $actor);
        });
    }

    /**
     * Link someone who is already an active user of the company.
     *
     * @throws ValidationException
     */
    public function linkExisting(Professional $professional, int $userId, User $actor): void
    {
        DB::transaction(function () use ($professional, $userId, $actor): void {
            $professional = $this->lockUnlinked($professional);

            $isMember = TenantUser::query()->forTenant($professional->tenant_id)->where('user_id', $userId)->where('status', MembershipStatus::Active->value)->exists();

            if (! $isMember) {
                throw ValidationException::withMessages(['user_id' => ['Escolha um usuário ativo desta empresa.']]);
            }

            if (Professional::query()->forTenant($professional->tenant_id)->where('user_id', $userId)->exists()) {
                throw ValidationException::withMessages(['user_id' => ['Este usuário já está ligado a outro profissional.']]);
            }

            $this->link($professional, $userId, $actor);
        });
    }

    /**
     * Take the access away. A login that exists only for the field app is suspended too, which frees its seat; a panel
     * user keeps the panel.
     */
    public function remove(Professional $professional, User $actor): void
    {
        DB::transaction(function () use ($professional, $actor): void {
            $professional = Professional::query()->whereKey($professional->getKey())->lockForUpdate()->firstOrFail();

            if ($professional->user_id === null) {
                return;
            }

            $userId = $professional->user_id;
            $professional->forceFill(['user_id' => null])->save();

            $membership = TenantUser::query()->forTenant($professional->tenant_id)->where('user_id', $userId)->where('role', TenantRole::Field->value)->first();

            if ($membership !== null) {
                $this->users->deactivate($membership, $actor);
            }

            $this->auditLogger->record('professional.field_access_removed', $professional->tenant, $professional, ['user_id' => $userId], $actor);
        });
    }

    private function lockUnlinked(Professional $professional): Professional
    {
        $professional = Professional::query()->whereKey($professional->getKey())->lockForUpdate()->firstOrFail();

        if ($professional->user_id !== null) {
            throw ValidationException::withMessages(['user_id' => ['Este profissional já tem acesso ao aplicativo.']]);
        }

        return $professional;
    }

    private function link(Professional $professional, int $userId, User $actor): void
    {
        $professional->forceFill(['user_id' => $userId])->save();

        $this->auditLogger->record('professional.field_access_granted', $professional->tenant, $professional, ['user_id' => $userId], $actor);
    }
}
