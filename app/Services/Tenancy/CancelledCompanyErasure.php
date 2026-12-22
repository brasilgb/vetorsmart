<?php

namespace App\Services\Tenancy;

use App\Enums\ChargeStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\BillingCharge;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Billing\BillingEnforcement;
use App\Services\OperationalNotifier;
use App\Services\Websites\WebsiteMedia;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Erases the data of companies whose subscription was cancelled more than a set number of days ago
 * (platform.company_erasure). The owners are always warned first, and the notice period counts from that warning, so a
 * company cancelled long before the routine was turned on also gets it.
 *
 * What stays is the billing history (RETAINED_TABLES) with the name and the document of the company. Everything else
 * goes: customers, requests, agenda, field records, conversations, site and its images, support tickets, and the users
 * who belong to no other company. The removal cannot be undone.
 */
class CancelledCompanyErasure
{
    /**
     * Tables with company rows that are erased, children before parents.
     *
     * @var list<string>
     */
    public const array ERASED_TABLES = [
        'assistant_operations',
        'assistant_messages',
        'assistant_conversations',
        'assistant_usage',
        'assistant_settings',
        'field_checks',
        'appointments',
        'quote_items',
        'quotes',
        'service_request_events',
        'service_requests',
        'professional_blocks',
        'portal_listing_areas',
        'portal_listings',
        'website_versions',
        'tenant_websites',
        'tenant_domains',
        'professional_services',
        'professional_availabilities',
        'professionals',
        'services',
        'service_categories',
        'customers',
        'growth_events',
        'ai_credit_entries',
        'ai_credit_accounts',
        'support_tickets',
        'tenant_notifications',
        'notification_deliveries',
        'tenant_settings',
        'tenant_users',
    ];

    /**
     * Tables with company rows that stay, as the billing history.
     *
     * @var list<string>
     */
    public const array RETAINED_TABLES = [
        'ai_credit_purchases',
        'billing_charges',
        'subscription_events',
        'subscriptions',
    ];

    /**
     * Audit entries kept: only the ones about billing. The others may describe customers and users.
     *
     * @var list<string>
     */
    private const array RETAINED_AUDIT_PREFIXES = ['subscription.', 'billing.', 'ai_credits.'];

    public function __construct(
        private BillingEnforcement $enforcement,
        private OperationalNotifier $notifier,
        private AuditLogger $auditLogger,
    ) {}

    public function enabled(): bool
    {
        return config('platform.company_erasure.enabled') === true;
    }

    /**
     * While billing is not in force a cancelled company keeps using the panel, so nothing is due.
     */
    public function inForce(): bool
    {
        return $this->enabled() && $this->enforcement->active();
    }

    /**
     * Tables with a tenant_id column that are neither erased nor retained. The routine refuses to run while there is
     * one, so a new table can never be left behind unnoticed.
     *
     * @return list<string>
     */
    public function unclassifiedTables(): array
    {
        $known = [...self::ERASED_TABLES, ...self::RETAINED_TABLES, 'audit_logs'];

        return array_values(array_filter(
            Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false),
            fn (string $table): bool => ! in_array($table, $known, true) && Schema::hasColumn($table, 'tenant_id'),
        ));
    }

    /**
     * When the data of this cancelled company is erased, or null when it is not going to be. Before the warning is sent
     * it is the earliest possible date.
     */
    public function dueDate(Subscription $subscription): ?CarbonInterface
    {
        if ($subscription->status !== SubscriptionStatus::Cancelled || $subscription->cancelled_at === null || $subscription->tenant->data_erased_at !== null) {
            return null;
        }

        $due = CarbonImmutable::parse($subscription->cancelled_at)->addDays($this->days());
        $warned = $this->warnedAt($subscription);
        $afterNotice = CarbonImmutable::parse($warned ?? now())->addDays($this->noticeDays());

        return $due->max($afterNotice);
    }

    /**
     * Cancelled companies whose owners have to be warned now.
     *
     * @return Collection<int, Subscription>
     */
    public function toWarn(?int $tenantId = null): Collection
    {
        return $this->cancelledSince(now()->subDays(max(0, $this->days() - $this->noticeDays())), $tenantId)
            ->filter(fn (Subscription $subscription): bool => $this->warnedAt($subscription) === null)
            ->values();
    }

    /**
     * Cancelled companies whose data has to be erased now.
     *
     * @return Collection<int, Subscription>
     */
    public function toErase(?int $tenantId = null): Collection
    {
        return $this->cancelledSince(now()->subDays($this->days()), $tenantId)
            ->filter(fn (Subscription $subscription): bool => $this->isDue($subscription))
            ->values();
    }

    /**
     * Warn the owners, in the panel and by e-mail, once per cancellation.
     */
    public function warn(Subscription $subscription): bool
    {
        return DB::transaction(function () use ($subscription): bool {
            $subscription = $this->locked($subscription);

            if ($subscription->status !== SubscriptionStatus::Cancelled || $this->warnedAt($subscription) !== null) {
                return false;
            }

            $tenant = $subscription->tenant;
            $tenant->forceFill(['erasure_notified_at' => now()])->save();
            $date = $this->dueDate($subscription)?->setTimezone($tenant->timezone)->format('d/m/Y');

            $this->notifier->billingNotice(
                $tenant,
                "erasure:{$subscription->getKey()}:{$subscription->cancelled_at?->format('YmdHis')}",
                'Os dados da sua empresa serão apagados',
                "A assinatura foi cancelada. Em {$date}, clientes, agenda, solicitações, conversas, site e usuários serão apagados de forma definitiva. Para manter os dados, contrate novamente em Minha Assinatura antes dessa data.",
            );

            return true;
        });
    }

    /**
     * Erase one company. The status is checked again under the same lock used by the payment, so a company that just
     * contracted again is never erased.
     *
     * @return array<string, int>|null Rows removed per table, or null when the company is no longer due.
     */
    public function erase(Subscription $subscription): ?array
    {
        if (($unclassified = $this->unclassifiedTables()) !== []) {
            throw new RuntimeException('Tabelas sem regra de exclusão: '.implode(', ', $unclassified).'.');
        }

        $counts = DB::transaction(function () use ($subscription): ?array {
            $subscription = $this->locked($subscription);

            if (! $this->isDue($subscription)) {
                return null;
            }

            $tenant = $subscription->tenant;
            $users = $this->usersOnlyIn($tenant);
            $counts = $this->deleteRows($tenant);
            $counts['users'] = $this->deleteUsers($users);

            $tenant->forceFill([
                'status' => TenantStatus::Cancelled,
                'retained_document' => $tenant->document,
                'document' => null,
                'email' => null,
                'phone' => null,
                'data_erased_at' => now(),
            ])->save();

            $this->auditLogger->record('platform.company_erased', $tenant, $tenant, ['cancelled_at' => $subscription->cancelled_at?->toDateTimeString(), 'removed' => array_filter($counts)]);

            return $counts;
        });

        if ($counts !== null) {
            $this->deleteImages($subscription->tenant_id);
        }

        return $counts;
    }

    /**
     * Remove images left by an erasure that was interrupted after its transaction.
     */
    public function sweepImages(): void
    {
        Tenant::query()->whereNotNull('data_erased_at')->pluck('id')->each(fn (int $id) => $this->deleteImages($id));
    }

    private function days(): int
    {
        return max(1, (int) config('platform.company_erasure.days'));
    }

    private function noticeDays(): int
    {
        return max(1, (int) config('platform.company_erasure.notice_days'));
    }

    /**
     * The warning of the current cancellation. One from an earlier cancellation does not count.
     */
    private function warnedAt(Subscription $subscription): ?CarbonInterface
    {
        $warned = $subscription->tenant->erasure_notified_at;

        return $warned !== null && $subscription->cancelled_at !== null && $warned->gte($subscription->cancelled_at) ? $warned : null;
    }

    private function isDue(Subscription $subscription): bool
    {
        return $this->warnedAt($subscription) !== null
            && ($this->dueDate($subscription)?->isPast() ?? false)
            && ! $this->isContractingAgain($subscription);
    }

    /**
     * A charge that can still be paid: the company may be coming back, and boletos take a few days to be confirmed.
     */
    private function isContractingAgain(Subscription $subscription): bool
    {
        return BillingCharge::query()
            ->where('subscription_id', $subscription->getKey())
            ->whereIn('status', [ChargeStatus::Pending->value, ChargeStatus::Waiting->value])
            ->where('due_date', '>=', now()->subDays(5)->toDateString())
            ->exists();
    }

    /**
     * @return Collection<int, Subscription>
     */
    private function cancelledSince(CarbonInterface $limit, ?int $tenantId): Collection
    {
        return Subscription::query()
            ->with('tenant')
            ->where('status', SubscriptionStatus::Cancelled->value)
            ->where('cancelled_at', '<=', $limit)
            ->when($tenantId !== null, fn (Builder $query) => $query->where('tenant_id', $tenantId))
            ->whereHas('tenant', fn (Builder $query) => $query->whereNull('data_erased_at'))
            ->orderBy('id')
            ->get();
    }

    private function locked(Subscription $subscription): Subscription
    {
        return Subscription::query()->with('tenant')->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Users of this company who belong to no other one. Platform administrators are never included.
     *
     * @return Collection<int, string> E-mails by user id.
     */
    private function usersOnlyIn(Tenant $tenant): Collection
    {
        return User::query()
            ->where('is_root_admin', false)
            ->whereIn('id', TenantUser::query()->where('tenant_id', $tenant->getKey())->select('user_id'))
            ->whereNotIn('id', TenantUser::query()->where('tenant_id', '!=', $tenant->getKey())->select('user_id'))
            ->pluck('email', 'id');
    }

    /**
     * @return array<string, int>
     */
    private function deleteRows(Tenant $tenant): array
    {
        $id = $tenant->getKey();
        $counts = [];

        // Release the publication pointer first, so the published versions can be removed.
        DB::table('tenant_websites')->where('tenant_id', $id)->update(['published_version_id' => null]);

        foreach (self::ERASED_TABLES as $table) {
            $counts[$table] = DB::table($table)->where('tenant_id', $id)->delete();
        }

        $audit = DB::table('audit_logs')->where('tenant_id', $id);

        foreach (self::RETAINED_AUDIT_PREFIXES as $prefix) {
            $audit->where('action', 'not like', $prefix.'%');
        }

        $counts['audit_logs'] = $audit->delete();

        return $counts;
    }

    /**
     * @param  Collection<int, string>  $users
     */
    private function deleteUsers(Collection $users): int
    {
        DB::table('sessions')->whereIn('user_id', $users->keys())->delete();
        DB::table('password_reset_tokens')->whereIn('email', $users->values())->delete();

        return DB::table('users')->whereIn('id', $users->keys())->delete();
    }

    private function deleteImages(int $tenantId): void
    {
        Storage::disk(WebsiteMedia::DISK)->deleteDirectory('websites/'.$tenantId);
    }
}
