<?php

use App\Enums\BillingSource;
use App\Enums\ChargeStatus;
use App\Enums\PaymentMethod;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCharge;
use App\Models\BillingSetting;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Billing\BillingCycle;
use App\Services\Billing\ChargeService;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * A billet takes days to clear: asking for one gives an overdue company three business days of access, and the daily
 * routine suspends it if Efí does not confirm the payment. Efí is always faked.
 */
beforeEach(function () {
    // Friday: three business days go up to Wednesday, 11/11.
    $this->travelTo('2026-11-06 15:00:00');
    enableBillingEnforcement();
    Notification::fake();
    Plan::professional()->forceFill(['price_cents' => 14990])->save();
    BillingSetting::current()->forceFill([
        'efi_pix_client_id' => 'pix-id', 'efi_pix_client_secret' => 'pix-secret', 'efi_pix_certificate' => 'cert', 'efi_pix_key' => 'chave',
        'efi_charges_client_id' => 'charges-id', 'efi_charges_client_secret' => 'charges-secret', 'webhook_secret' => 'segredo', 'grace_days' => 3,
    ])->save();

    $this->remote = ['status' => 'waiting'];
    $this->pixStatus = 'ATIVA';
    $this->billets = 0;
    Http::fake(function (HttpRequest $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/oauth/token'), str_ends_with($path, '/v1/authorize') => Http::response(['access_token' => 'token', 'expires_in' => 600]),
            str_ends_with($path, '/v1/charge/one-step') => Http::response(['data' => ['charge_id' => 900 + ++$this->billets, 'link' => 'https://efi.test/b', 'barcode' => '2379', 'pix' => ['qrcode' => '000201']]]),
            str_contains($path, '/v1/notification/') => Http::response(['data' => [['id' => 1, 'identifiers' => ['charge_id' => $this->notifiedCharge], 'status' => ['current' => 'paid']]]]),
            str_contains($path, '/v1/charge/') => Http::response(['data' => $this->remote]),
            str_contains($path, '/v2/cob/') => Http::response(['txid' => basename($path), 'status' => $request->method() === 'PATCH' ? 'REMOVIDA_PELO_USUARIO_RECEBEDOR' : $this->pixStatus, 'pixCopiaECola' => '000201', 'pix' => $this->pixStatus === 'CONCLUIDA' ? [['valor' => '149.90']] : []]),
            default => Http::response([], 500),
        };
    });

    $this->tenant = Tenant::factory()->create(['document' => '12345678000199', 'timezone' => 'America/Sao_Paulo']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);
    $this->subscription = app(SubscriptionService::class)->startTrial($this->tenant, BillingSource::System);
    $this->suspend = fn () => $this->subscription->forceFill(['status' => SubscriptionStatus::Suspended, 'trial_ends_at' => now()->subDays(6), 'grace_ends_at' => now()->subDays(3)])->save();
    $this->billet = fn () => $this->actingAs($this->owner)->post('/assinatura/contratar', ['method' => 'boleto'])->assertSessionHasNoErrors()->assertRedirect('/assinatura');
});

test('the billet of a suspended company gives access at once for three business days, then suspends it again unpaid', function () {
    ($this->suspend)();
    $this->actingAs($this->owner)->get('/clientes')->assertRedirect('/assinatura');

    ($this->billet)();

    expect($this->subscription->fresh()->status)->toBe(SubscriptionStatus::PastDue)
        ->and($this->tenant->toLocal($this->subscription->fresh()->grace_ends_at)->format('Y-m-d H:i'))->toBe('2026-11-11 23:59')
        ->and(BillingCharge::query()->sole()->status)->toBe(ChargeStatus::Waiting);
    $this->actingAs($this->owner)->get('/clientes')->assertOk();
    $this->actingAs($this->owner)->get('/assinatura')->assertInertia(fn ($page) => $page->where('subscription.billet_release_until', '11/11/2026'));

    $this->travelTo('2026-11-11 15:00:00');
    app(BillingCycle::class)->run();
    expect($this->subscription->fresh()->status)->toBe(SubscriptionStatus::PastDue);

    $this->travelTo('2026-11-12 08:30:00');
    app(BillingCycle::class)->run();
    expect($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Suspended);
});

test('a second billet in the same unpaid period gives no new access, but can still be issued after the first expires', function () {
    ($this->suspend)();
    ($this->billet)();
    $this->remote = ['status' => 'expired'];
    $this->travelTo('2026-11-12 08:30:00');
    app(BillingCycle::class)->run();
    expect(BillingCharge::query()->sole()->status)->toBe(ChargeStatus::Cancelled);

    ($this->billet)();

    $charge = BillingCharge::query()->sole();
    expect($charge->status)->toBe(ChargeStatus::Waiting)
        ->and($charge->gateway_id)->toBe('902')
        ->and($charge->due_date->isFuture())->toBeTrue()
        ->and($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Suspended);
});

test('a billet paid on its last day still settles the period after another one was issued in its place', function () {
    ($this->suspend)();
    ($this->billet)();
    $this->remote = ['status' => 'unpaid'];
    $this->travelTo('2026-11-12 08:30:00');
    app(BillingCycle::class)->run();
    ($this->billet)();
    $charge = BillingCharge::query()->sole();
    expect($charge->gateway_id)->toBe('902');

    $this->notifiedCharge = 901;
    $this->remote = ['charge_id' => 901, 'custom_id' => 'outro-sistema-'.$charge->id, 'status' => 'paid', 'paid_value' => 14990];
    $this->postJson('/api/webhooks/efi/segredo/cobrancas', ['notification' => 'aviso-1'])->assertOk()->assertJson(['ignored' => 1]);
    expect($charge->fresh()->status)->toBe(ChargeStatus::Waiting);

    $this->remote['custom_id'] = 'vsmart-charge-'.$charge->id;
    $this->postJson('/api/webhooks/efi/segredo/cobrancas', ['notification' => 'aviso-2'])->assertOk()->assertJson(['processed' => 1]);
    expect($charge->fresh()->status)->toBe(ChargeStatus::Paid)
        ->and($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

test('a billet that clears within the release activates the company and gives the right back for the next period', function () {
    ($this->suspend)();
    ($this->billet)();
    $this->remote = ['status' => 'paid', 'paid_value' => 14990];
    $this->travelTo('2026-11-12 08:30:00');

    app(BillingCycle::class)->run();

    expect($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($this->subscription->fresh()->billet_release_until)->toBeNull();
});

test('choosing the billet replaces an open Pix, which is removed at Efí first', function () {
    ($this->suspend)();
    app(ChargeService::class)->openFor($this->subscription->fresh(), PaymentMethod::Pix);

    ($this->billet)();

    $charge = BillingCharge::query()->sole();
    expect($charge->method)->toBe(PaymentMethod::Billet)
        ->and($charge->status)->toBe(ChargeStatus::Waiting)
        ->and($this->subscription->fresh()->status)->toBe(SubscriptionStatus::PastDue);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && str_contains($request->url(), '/v2/cob/VSMART'));
});

test('a Pix already paid is settled instead of being replaced by a billet', function () {
    ($this->suspend)();
    app(ChargeService::class)->openFor($this->subscription->fresh(), PaymentMethod::Pix);
    $this->pixStatus = 'CONCLUIDA';

    $this->actingAs($this->owner)->post('/assinatura/contratar', ['method' => 'boleto'])->assertSessionHasErrors('method');

    expect($this->billets)->toBe(0)
        ->and($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

test('Pix gives no access before the confirmation, and a company up to date does not spend the release', function () {
    $this->actingAs($this->owner)->post('/assinatura/contratar', ['method' => 'boleto'])->assertSessionHasNoErrors();
    expect($this->subscription->fresh()->billet_release_until)->toBeNull()
        ->and($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Trialing);

    BillingCharge::query()->delete();
    ($this->suspend)();
    $this->actingAs($this->owner)->post('/assinatura/contratar', ['method' => 'pix'])->assertSessionHasNoErrors();
    expect($this->subscription->fresh()->status)->toBe(SubscriptionStatus::Suspended);
});
