<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two plans replace the single one: Profissional (one user) and Equipe (five users, more at a monthly price each),
     * both with the three cycles. Their prices start as not approved, so no real charge is issued before the RootAdmin
     * approves them.
     *
     * Contracts are kept: a subscription that already has a price or a charge stays on the previous plan, which is no
     * longer offered. A subscription that never contracted anything moves to the smallest new plan that fits its
     * active users. Without any subscription left, the previous plan is removed.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('scheduled_plan_id')->nullable()->after('plan_id')->constrained('plans')->restrictOnDelete();
        });

        Schema::table('billing_charges', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('subscription_id')->constrained('plans')->restrictOnDelete();
        });

        DB::table('billing_charges')->update(['plan_id' => DB::raw('(select plan_id from subscriptions where subscriptions.id = billing_charges.subscription_id)')]);

        $previous = DB::table('plans')->where('code', 'principal')->first();
        $common = [
            'trial_days' => $previous->trial_days ?? 14,
            'ai_monthly_credits' => $previous->ai_monthly_credits ?? null,
            'promotional_discount_percent' => $previous->promotional_discount_percent ?? 0,
            'promotional_until' => $previous->promotional_until ?? null,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $professional = DB::table('plans')->insertGetId([
            ...$common,
            'code' => 'profissional',
            'name' => 'Profissional',
            'description' => 'Para quem trabalha sozinho: todos os recursos do painel, com um usuário.',
            'price_cents' => 13990,
            'semiannual_price_cents' => 71940,
            'annual_price_cents' => 131880,
            'included_users' => 1,
            'extra_user_price_cents' => null,
        ]);

        $team = DB::table('plans')->insertGetId([
            ...$common,
            'code' => 'equipe',
            'name' => 'Equipe',
            'description' => 'Para empresas com equipe: todos os recursos do painel, com cinco usuários e a opção de incluir mais.',
            'price_cents' => 21990,
            'semiannual_price_cents' => 113940,
            'annual_price_cents' => 209880,
            'included_users' => 5,
            'extra_user_price_cents' => 1990,
        ]);

        if ($previous === null) {
            return;
        }

        DB::table('subscriptions')
            ->where('plan_id', $previous->id)
            ->whereNull('price_cents')
            ->whereNotExists(fn ($query) => $query->from('billing_charges')->whereColumn('billing_charges.subscription_id', 'subscriptions.id'))
            ->get()
            ->each(function (object $subscription) use ($previous, $professional, $team): void {
                $active = DB::table('tenant_users')->where('tenant_id', $subscription->tenant_id)->where('status', 'active')->count();
                $seats = ($previous->included_users ?? 0) + ($subscription->scheduled_extra_seats ?? $subscription->extra_seats);
                $fitsAlone = $active <= 1 && (int) $subscription->extra_seats === 0 && $subscription->scheduled_extra_seats === null;

                DB::table('subscriptions')->where('id', $subscription->id)->update([
                    'plan_id' => $fitsAlone ? $professional : $team,
                    'extra_seats' => $fitsAlone ? 0 : max(0, $seats - 5),
                    'scheduled_extra_seats' => null,
                ]);
            });

        if (DB::table('subscriptions')->where('plan_id', $previous->id)->exists()) {
            DB::table('plans')->where('id', $previous->id)->update(['active' => false, 'updated_at' => now()]);
        } else {
            DB::table('plans')->where('id', $previous->id)->delete();
        }
    }

    /**
     * Back to the single plan. The previous plan is created again when it was removed.
     */
    public function down(): void
    {
        $previousId = DB::table('plans')->where('code', 'principal')->value('id') ?? DB::table('plans')->insertGetId([
            'code' => 'principal',
            'name' => 'VetorSmart Completo',
            'description' => 'Plano completo: todas as funcionalidades do painel, com ciclos mensal, semestral e anual.',
            'price_cents' => 13990,
            'semiannual_price_cents' => 71940,
            'annual_price_cents' => 131880,
            'included_users' => 3,
            'extra_user_price_cents' => 1990,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('billing_charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_plan_id');
        });

        DB::table('subscriptions')->whereIn('plan_id', DB::table('plans')->whereIn('code', ['profissional', 'equipe'])->pluck('id'))->update(['plan_id' => $previousId]);
        DB::table('plans')->where('id', $previousId)->update(['active' => true]);
        DB::table('plans')->whereIn('code', ['profissional', 'equipe'])->delete();
    }
};
