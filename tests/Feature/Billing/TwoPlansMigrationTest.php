<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * The move from the single plan to Profissional and Equipe. Contracts keep the plan and the price they have.
 */
/**
 * The migration changes tables, and MySQL commits the test transaction when that happens: the next test starts from a
 * fresh database.
 */
afterEach(fn () => RefreshDatabaseState::$migrated = false);

function subscribed(Plan $plan, int $users, array $state = []): Subscription
{
    $tenant = Tenant::factory()->create();

    for ($index = 0; $index < $users; $index++) {
        TenantUser::factory()->create(['tenant_id' => $tenant->id, 'user_id' => User::factory()->create()->id]);
    }

    $subscription = new Subscription;
    $subscription->forceFill(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addDays(5), ...$state])->save();

    return $subscription;
}

test('trials move to the plan that fits, and contracts keep the previous plan and price', function () {
    $migration = require collect(glob(database_path('migrations/*_create_professional_and_team_plans.php')))->sole();
    $migration->down();

    $previous = Plan::query()->where('code', 'principal')->sole();
    $alone = subscribed($previous, 1);
    $team = subscribed($previous, 3);
    $many = subscribed($previous, 7, ['extra_seats' => 4]);
    $contracted = subscribed($previous, 3, ['price_cents' => 13990]);

    $migration->up();

    expect($alone->fresh()->plan->code)->toBe('profissional')
        ->and($team->fresh()->plan->code)->toBe('equipe')
        ->and($team->fresh()->extra_seats)->toBe(0)
        ->and($many->fresh()->plan->code)->toBe('equipe')
        ->and($many->fresh()->extra_seats)->toBe(2)
        ->and($contracted->fresh()->plan->code)->toBe('principal')
        ->and($contracted->fresh()->quote()['total_cents'])->toBe(13990)
        ->and(Plan::offered()->pluck('code')->all())->toBe(['profissional', 'equipe']);
});
