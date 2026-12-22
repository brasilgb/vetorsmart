<?php

use App\Enums\BillingSource;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\BillingCharge;
use App\Models\BillingSetting;
use App\Models\Plan;
use App\Models\Segment;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Billing\BillingCycle;
use App\Services\Billing\ChargeService;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/**
 * The two plans: Profissional (one user) and Equipe (five users, more at a monthly price each), and the change between
 * them. Efí is always Http::fake.
 */
beforeEach(function () {
    enableBillingEnforcement();
    Notification::fake();
    Http::fake(['*' => fn (HttpRequest $request) => Http::response([
        'access_token' => 'token', 'expires_in' => 3600,
        'txid' => basename((string) parse_url($request->url(), PHP_URL_PATH)), 'status' => 'ATIVA', 'pixCopiaECola' => 'pix',
    ])]);
    BillingSetting::current()->forceFill([
        'efi_pix_client_id' => 'id-teste', 'efi_pix_client_secret' => 'secret-teste',
        'efi_pix_certificate' => "-----BEGIN CERTIFICATE-----\nteste\n-----END CERTIFICATE-----", 'efi_pix_key' => 'chave-teste',
    ])->save();

    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);
    $this->subscription = app(SubscriptionService::class)->startTrial($this->tenant, BillingSource::System);
    app(SubscriptionService::class)->choosePaymentMethod($this->subscription, PaymentMethod::Pix, $this->owner);
});

function joinCompany(Tenant $tenant, int $count): void
{
    for ($index = 0; $index < $count; $index++) {
        TenantUser::factory()->create(['tenant_id' => $tenant->id, 'user_id' => User::factory()->create()->id]);
    }
}

function payNow(Subscription $subscription): BillingCharge
{
    $charge = app(ChargeService::class)->openFor($subscription->fresh(), PaymentMethod::Pix);
    app(ChargeService::class)->settleManually($charge, User::factory()->rootAdmin()->create(), 'Pagamento de homologação');

    return $charge;
}

test('Profissional is for one user and tells how to add more people', function () {
    $this->actingAs($this->owner)->post('/equipe', ['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026', 'role' => 'operator'])
        ->assertSessionHasErrors(['seats' => 'O plano Profissional é para um usuário. Para incluir mais pessoas, mude para o plano Equipe em Minha Assinatura.']);

    $this->actingAs($this->owner)->post('/assinatura/vagas', ['extra_seats' => 1])
        ->assertSessionHasErrors(['extra_seats' => 'O plano Profissional não aceita usuários adicionais. Mude para o plano Equipe para incluir mais pessoas.']);
});

test('in the trial the plan changes at once and the first charge is for it', function (string $interval, int $amount) {
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe'])->assertRedirect('/assinatura')->assertSessionHasNoErrors();
    joinCompany($this->tenant, 3);

    $this->actingAs($this->owner)->post('/assinatura/contratar', ['method' => 'pix', 'interval' => $interval]);
    $charge = BillingCharge::query()->sole();

    expect($this->subscription->fresh()->plan->code)->toBe(Plan::TEAM)
        ->and($charge->plan_id)->toBe(Plan::team()->id)
        ->and($charge->amount_cents)->toBe($amount)
        ->and(AuditLog::query()->where('action', 'subscription.plan_changed')->count())->toBe(1);
})->with([
    'mensal' => ['monthly', 21990],
    'semestral' => ['semiannual', 113940],
    'anual' => ['annual', 209880],
]);

test('the plan can be changed in the trial before billing is in force', function () {
    config(['platform.billing_enforcement_enabled' => false]);

    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe'])->assertSessionHasNoErrors();

    expect($this->subscription->fresh()->plan->code)->toBe(Plan::TEAM);
});

test('with a paid period the new plan is charged in the renewal and starts when it is paid', function () {
    payNow($this->subscription);

    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe'])->assertSessionHasNoErrors();
    $subscription = $this->subscription->fresh();

    expect($subscription->plan->code)->toBe(Plan::PROFESSIONAL)
        ->and($subscription->scheduledPlan->code)->toBe(Plan::TEAM)
        ->and($subscription->quote()['total_cents'])->toBe(21990);

    $this->travelTo($subscription->current_period_end->copy()->subDays(3));
    app(BillingCycle::class)->run();
    $renewal = BillingCharge::query()->latest('id')->firstOrFail();

    expect($renewal->amount_cents)->toBe(21990)
        ->and($this->subscription->fresh()->plan->code)->toBe(Plan::PROFESSIONAL);

    app(ChargeService::class)->settleManually($renewal, User::factory()->rootAdmin()->create(), 'Pagamento de homologação');
    $subscription = $this->subscription->fresh();

    expect($subscription->plan->code)->toBe(Plan::TEAM)
        ->and($subscription->scheduled_plan_id)->toBeNull()
        ->and($subscription->price_cents)->toBe(21990)
        ->and($subscription->extra_user_price_cents)->toBe(1990);

    // The price charged is now the contracted one: a later increase does not reach it.
    Plan::team()->forceFill(['price_cents' => 29990])->save();
    expect($subscription->fresh()->quote()['total_cents'])->toBe(21990);
});

test('choosing the current plan again withdraws the change and keeps the contracted price', function () {
    payNow($this->subscription);
    Plan::professional()->forceFill(['price_cents' => 15990])->save();

    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe']);
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'profissional'])->assertSessionHasNoErrors();
    $subscription = $this->subscription->fresh();

    expect($subscription->scheduled_plan_id)->toBeNull()
        ->and($subscription->quote()['total_cents'])->toBe(13990);
});

test('the plan does not change while a charge is open', function () {
    app(ChargeService::class)->openFor($this->subscription, PaymentMethod::Pix);

    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe'])
        ->assertSessionHasErrors(['plan_code' => 'Há uma cobrança em aberto. Pague-a ou aguarde o vencimento antes de trocar de plano.']);

    expect($this->subscription->fresh()->plan->code)->toBe(Plan::PROFESSIONAL);
});

test('going to Profissional requires a single active user, and a scheduled reduction holds new activations', function () {
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe']);
    joinCompany($this->tenant, 1);
    payNow($this->subscription);

    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'profissional'])
        ->assertSessionHasErrors(['plan_code' => 'O plano Profissional é para 1 usuário, e há 2 ativos. Desative os demais antes de trocar.']);

    $member = TenantUser::query()->where('tenant_id', $this->tenant->id)->where('user_id', '!=', $this->owner->id)->firstOrFail();
    $this->actingAs($this->owner)->delete("/equipe/{$member->id}");
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'profissional'])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->post("/equipe/{$member->id}/ativar")->assertSessionHasErrors('seats');
});

test('users beyond the five of Equipe are charged per month', function () {
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'equipe']);
    $this->actingAs($this->owner)->post('/assinatura/vagas', ['extra_seats' => 2])->assertSessionHasNoErrors();

    expect(app(ChargeService::class)->openFor($this->subscription->fresh(), PaymentMethod::Pix)->amount_cents)->toBe(21990 + 2 * 1990);
});

test('only the owner changes the plan, and only to an offered one', function () {
    $this->subscription->forceFill(['plan_id' => Plan::team()->id])->save();
    $admin = User::factory()->create();
    TenantUser::factory()->admin()->create(['tenant_id' => $this->tenant->id, 'user_id' => $admin->id]);

    $this->actingAs($admin)->post('/assinatura/plano', ['plan_code' => 'profissional'])->assertForbidden();
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'inexistente'])->assertSessionHasErrors('plan_code');

    Plan::professional()->forceFill(['active' => false])->save();
    $this->actingAs($this->owner)->post('/assinatura/plano', ['plan_code' => 'profissional'])->assertSessionHasErrors(['plan_code' => 'Este plano não está disponível.']);
});

test('Minha Assinatura offers the two plans and marks the current one', function () {
    $this->actingAs($this->owner)->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('plans', 2)
        ->where('subscription.plan_code', 'profissional')
        ->where('plans.1.code', 'equipe')
        ->where('plans.1.cycles.0.total', 'R$ 219,90'));
});

test('the company starts in the plan chosen when registering', function (?string $chosen, string $expected) {
    $this->post('/register', array_filter([
        'company_name' => 'Clima Nova', 'segment_id' => Segment::factory()->create(['active' => true])->id,
        'name' => 'Rita', 'email' => 'rita@example.test', 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026',
        'plan_code' => $chosen,
    ]))->assertSessionHasNoErrors();

    $tenant = Tenant::query()->where('name', 'Clima Nova')->sole();
    expect(Subscription::query()->forTenant($tenant)->sole()->plan->code)->toBe($expected);
})->with([
    'sem escolha' => [null, 'profissional'],
    'Equipe' => ['equipe', 'equipe'],
]);
