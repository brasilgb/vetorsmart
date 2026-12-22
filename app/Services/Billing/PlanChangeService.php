<?php

namespace App\Services\Billing;

use App\Enums\BillingSource;
use App\Enums\ChargeStatus;
use App\Models\BillingCharge;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change of plan requested by the company, with the same rules as the cycle and the seats (no proportional charge or
 * credit exists):
 *
 * - a charge is open: refused, since it is for the plan chosen when it was created;
 * - nothing was ever paid (trial), or the company is contracting again: the new plan applies at once, with its prices;
 * - a period was already paid: the change is scheduled. The next charge is for the new plan, which starts when that
 *   charge is paid (SubscriptionService::periodPaid);
 * - the active users have to fit the new plan. Users beyond the ones included in it become additional seats.
 *
 * Choosing the current plan again withdraws a scheduled change.
 */
class PlanChangeService
{
    public function __construct(
        private SeatService $seats,
        private AuditLogger $auditLogger,
    ) {}

    public function change(Subscription $subscription, Plan $target, User $actor): Subscription
    {
        return DB::transaction(function () use ($subscription, $target, $actor): Subscription {
            // The tenant row is locked first, like in SeatService, so no user is activated while the plan changes.
            $subscription->tenant()->lockForUpdate()->first();
            $subscription = Subscription::query()->with(['plan', 'scheduledPlan', 'tenant'])->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            if ($target->is($subscription->billingPlan())) {
                return $subscription;
            }

            if ($this->hasOpenCharge($subscription)) {
                throw ValidationException::withMessages(['plan_code' => ['Há uma cobrança em aberto. Pague-a ou aguarde o vencimento antes de trocar de plano.']]);
            }

            if ($target->is($subscription->plan)) {
                $subscription->forceFill(['scheduled_plan_id' => null, 'scheduled_extra_seats' => null])->save();
                $this->record($subscription, 'plan_change_withdrawn', $actor, "Mantido o plano {$target->name}.");

                return $subscription->unsetRelation('scheduledPlan');
            }

            if (! $target->active) {
                throw ValidationException::withMessages(['plan_code' => ['Este plano não está disponível.']]);
            }

            $interval = $subscription->scheduled_interval ?? $subscription->billing_interval;

            if ($target->priceFor($interval) === null) {
                throw ValidationException::withMessages(['plan_code' => ["O plano {$target->name} ainda não tem valor no ciclo {$interval->label()}."]]);
            }

            $extraSeats = $this->extraSeatsFor($subscription, $target);
            $immediate = ! $subscription->planChangeWaits();
            $previous = $subscription->plan;

            $subscription->forceFill($immediate
                ? ['plan_id' => $target->getKey(), 'scheduled_plan_id' => null, 'extra_seats' => $extraSeats, 'scheduled_extra_seats' => null, 'price_cents' => null, 'extra_user_price_cents' => null]
                : ['scheduled_plan_id' => $target->getKey(), 'scheduled_extra_seats' => $extraSeats])->save();

            $this->record($subscription, $immediate ? 'plan_changed' : 'plan_change_scheduled', $actor, $immediate
                ? "Plano: {$previous->name} → {$target->name}."
                : "Plano: {$previous->name} → {$target->name} na próxima cobrança; vale quando ela for paga.");
            $this->auditLogger->record('subscription.plan_changed', $subscription->tenant, $subscription, ['from' => $previous->code, 'to' => $target->code, 'scheduled' => ! $immediate], $actor);

            return $subscription->load(['plan', 'scheduledPlan']);
        });
    }

    /**
     * Additional seats needed in the new plan for the users active today.
     */
    private function extraSeatsFor(Subscription $subscription, Plan $target): int
    {
        if ($target->included_users === null) {
            return 0;
        }

        $active = $this->seats->activeUsers($subscription->tenant);
        $extra = max(0, $active - $target->included_users);

        if ($extra > 0 && ! $target->allowsExtraUsers()) {
            throw ValidationException::withMessages(['plan_code' => ["O plano {$target->name} é para {$target->included_users} usuário, e há {$active} ativos. Desative os demais antes de trocar."]]);
        }

        return $extra;
    }

    private function hasOpenCharge(Subscription $subscription): bool
    {
        return BillingCharge::query()->where('subscription_id', $subscription->getKey())
            ->whereIn('status', [ChargeStatus::Pending->value, ChargeStatus::Waiting->value])
            ->exists();
    }

    private function record(Subscription $subscription, string $type, User $actor, string $note): void
    {
        $event = new SubscriptionEvent;
        $event->forceFill([
            'tenant_id' => $subscription->tenant_id,
            'subscription_id' => $subscription->getKey(),
            'type' => $type,
            'from_status' => $subscription->status->value,
            'to_status' => $subscription->status->value,
            'source' => BillingSource::Company,
            'note' => $note,
            'user_id' => $actor->getKey(),
        ])->save();
    }
}
