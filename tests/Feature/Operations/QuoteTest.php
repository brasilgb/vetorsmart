<?php

use App\Enums\NotificationCategory;
use App\Enums\QuoteStatus;
use App\Enums\RequestStatus;
use App\Models\Customer;
use App\Models\Quote;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantNotification;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\OperationalMail;
use App\Services\Operations\QuoteLink;
use App\Services\Operations\QuoteService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total']);
    TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $this->owner = User::factory()->create();
    $this->operator = User::factory()->create(['name' => 'Ana']);
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);
    TenantUser::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->operator->id]);

    $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria Souza', 'email' => 'maria@example.com', 'whatsapp' => '11988887777']);
    $this->service = Service::factory()->fixed('150.00')->create(['tenant_id' => $this->tenant->id, 'name' => 'Instalação de split']);
    $this->request = ServiceRequest::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $this->customer->id, 'service_id' => $this->service->id, 'status' => RequestStatus::Requested]);
});

/**
 * Two lines (2 × 150,00 and 1,5 × 100,00 = 450,00) and a discount of 50,00.
 *
 * @return array<string, mixed>
 */
function quotePayload(object $test, array $overrides = []): array
{
    return [
        'items' => [
            ['service_id' => $test->service->id, 'description' => 'Instalação de split', 'quantity' => '2', 'unit_price' => '150,00'],
            ['service_id' => null, 'description' => 'Tubulação extra (metro)', 'quantity' => '1,5', 'unit_price' => '100'],
        ],
        'discount' => '50,00',
        'valid_until' => now()->addDays(10)->toDateString(),
        'notes' => "Garantia de 90 dias.\nPagamento na conclusão.",
        ...$overrides,
    ];
}

function sentQuote(object $test): Quote
{
    $test->actingAs($test->owner)->post("/solicitacoes/{$test->request->id}/propostas", quotePayload($test))->assertRedirect();
    $quote = Quote::query()->latest('id')->firstOrFail();
    $test->actingAs($test->owner)->post("/propostas/{$quote->id}/enviar")->assertRedirect();
    Notification::fake();

    return $quote->refresh();
}

function quotePath(string $url): string
{
    return str($url)->after((string) config('platform.public_url'))->value();
}

test('the editor opens with the service of the request and its price, and a draft is saved with totals computed on the server', function () {
    $this->actingAs($this->operator)->get("/solicitacoes/{$this->request->id}/propostas/nova")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('tenant/quotes/form')
            ->where('form.items.0.description', 'Instalação de split')
            ->where('form.items.0.unit_price', '150,00'));

    $this->actingAs($this->operator)->post("/solicitacoes/{$this->request->id}/propostas", quotePayload($this, ['items' => [
        ...quotePayload($this)['items'],
        ['service_id' => null, 'description' => 'Visita', 'quantity' => '1', 'unit_price' => '0,01'],
    ]]))->assertRedirect("/solicitacoes/{$this->request->id}");

    $quote = Quote::query()->with('items')->sole();

    expect($quote->status)->toBe(QuoteStatus::Draft)
        ->and($quote->number)->toBe(1)
        ->and($quote->subtotal_cents)->toBe(45001)
        ->and($quote->discount_cents)->toBe(5000)
        ->and($quote->total_cents)->toBe(40001)
        ->and($quote->items->pluck('total_cents')->all())->toBe([30000, 15000, 1])
        ->and($this->request->events()->where('type', 'quote')->exists())->toBeTrue();

    Notification::assertNothingSentTo(new AnonymousNotifiable);
});

test('numbers are sequential per company and amounts are rounded half up without floats', function () {
    $quotes = app(QuoteService::class);
    $data = ['items' => [['service_id' => null, 'description' => 'Item', 'quantity' => '1', 'unit_price_cents' => 100]], 'discount_cents' => 0, 'valid_until' => now()->addDays(5)->toDateString(), 'notes' => null];

    $other = Tenant::factory()->create();
    $otherRequest = ServiceRequest::factory()->create(['tenant_id' => $other->id, 'customer_id' => Customer::factory()->create(['tenant_id' => $other->id])->id]);

    expect($quotes->create($this->request, $data, $this->owner)->number)->toBe(1)
        ->and($quotes->create($this->request, $data, $this->owner)->number)->toBe(2)
        ->and($quotes->create($otherRequest, $data, $this->owner)->number)->toBe(1)
        ->and(QuoteService::lineTotal('1.5', 333))->toBe(500)
        ->and(QuoteService::lineTotal('0.33', 1000))->toBe(330)
        ->and(QuoteService::lineTotal('3', 12345))->toBe(37035);
});

test('invalid amounts, a discount above the items and a service of another company are refused', function () {
    $foreign = Service::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
    $url = "/solicitacoes/{$this->request->id}/propostas";

    $this->actingAs($this->owner)->post($url, quotePayload($this, ['discount' => '999,00']))->assertSessionHasErrors('discount');
    $this->actingAs($this->owner)->post($url, quotePayload($this, ['items' => [['service_id' => null, 'description' => 'X item', 'quantity' => '0', 'unit_price' => 'abc']]]))
        ->assertSessionHasErrors(['items.0.quantity', 'items.0.unit_price']);
    $this->actingAs($this->owner)->post($url, quotePayload($this, ['items' => [['service_id' => $foreign->id, 'description' => 'Alheio', 'quantity' => '1', 'unit_price' => '10']]]))
        ->assertSessionHasErrors('items.0.service_id');
    $this->actingAs($this->owner)->post($url, quotePayload($this, ['valid_until' => now()->subDay()->toDateString()]))->assertSessionHasErrors('valid_until');

    expect(Quote::query()->count())->toBe(0);
});

test('sending freezes the quote, e-mails the customer the link and supersedes the previous open quote', function () {
    $first = sentQuote($this);

    expect($first->status)->toBe(QuoteStatus::Sent)->and($first->sent_at)->not->toBeNull();

    // Frozen: the editor is closed and an update is refused.
    $this->actingAs($this->owner)->get("/propostas/{$first->id}/editar")->assertRedirect("/solicitacoes/{$this->request->id}");
    $this->actingAs($this->owner)->patch("/propostas/{$first->id}", quotePayload($this))->assertSessionHasErrors('quote');

    $this->actingAs($this->owner)->post("/propostas/{$first->id}/nova-versao")->assertRedirect();
    $second = Quote::query()->latest('id')->firstOrFail();

    expect($second->number)->toBe(2)->and($second->status)->toBe(QuoteStatus::Draft)->and($second->total_cents)->toBe($first->total_cents);

    $this->actingAs($this->owner)->post("/propostas/{$second->id}/enviar")->assertRedirect();

    expect($first->refresh()->status)->toBe(QuoteStatus::Cancelled)
        ->and($first->decision_reason)->toBe('Substituída pela proposta nº 2.')
        ->and($second->refresh()->status)->toBe(QuoteStatus::Sent);

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail, array $channels, object $notifiable): bool => $notifiable instanceof AnonymousNotifiable
        && array_key_exists('maria@example.com', (array) $notifiable->routeNotificationFor('mail'))
        && $mail->subjectLine === 'Proposta nº 2 · Clima Total Ltda'
        && str_contains((string) $mail->actionUrl, "/proposta/{$second->id}/"));
});

test('the customer approves through the link: the decision is recorded once, the request is ready to book and the team is told', function () {
    $quote = sentQuote($this);
    $links = app(QuoteLink::class);
    $page = quotePath($links->show($quote));

    $this->get($page)->assertOk()
        ->assertSee('Proposta nº 1')
        ->assertSee('Tubulação extra (metro)')
        ->assertSee('R$ 400,00')
        ->assertSee('Garantia de 90 dias.')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    $this->post(quotePath($links->approve($quote)))->assertSessionHasErrors('agree');
    expect($quote->refresh()->status)->toBe(QuoteStatus::Sent);

    $this->post(quotePath($links->approve($quote)), ['agree' => '1'], ['REMOTE_ADDR' => '203.0.113.9'])->assertRedirect($links->show($quote));
    $this->post(quotePath($links->approve($quote)), ['agree' => '1'])->assertRedirect($links->show($quote));

    $quote->refresh();
    $notices = TenantNotification::query()->forTenant($this->tenant)->where('category', NotificationCategory::QuoteDecided)->get();

    expect($quote->status)->toBe(QuoteStatus::Approved)
        ->and($quote->decided_by_user_id)->toBeNull()
        ->and($quote->decision_ip)->toBe('203.0.113.9')
        ->and($this->request->refresh()->status)->toBe(RequestStatus::Triaged)
        ->and($notices)->toHaveCount(2)
        ->and($notices->first()->title)->toBe('Proposta nº 1 aprovada por Maria Souza');

    $this->get($page)->assertOk()->assertSee('Você aprovou esta proposta')->assertDontSee('Aprovar proposta');
});

test('the customer rejects with a reason, and the team can record an answer received by phone', function () {
    $quote = sentQuote($this);
    $links = app(QuoteLink::class);

    $this->post(quotePath($links->reject($quote)), ['reason' => 'Achei caro'])->assertRedirect();

    expect($quote->refresh()->status)->toBe(QuoteStatus::Rejected)
        ->and($quote->decision_reason)->toBe('Achei caro')
        ->and($this->request->refresh()->status)->toBe(RequestStatus::Requested);

    $this->actingAs($this->owner)->post("/propostas/{$quote->id}/nova-versao");
    $revised = Quote::query()->latest('id')->firstOrFail();
    $this->actingAs($this->owner)->post("/propostas/{$revised->id}/enviar");
    $this->actingAs($this->operator)->post("/propostas/{$revised->id}/aprovar")->assertRedirect();

    expect($revised->refresh()->status)->toBe(QuoteStatus::Approved)
        ->and($revised->decided_by_user_id)->toBe($this->operator->id)
        ->and($revised->decision_ip)->toBeNull()
        ->and($this->request->events()->pluck('note')->implode(' '))->toContain('aprovada pelo cliente (registrado por Ana)');
});

test('an expired, tampered, superseded or draft link never takes a decision', function () {
    $quote = sentQuote($this);
    $links = app(QuoteLink::class);

    $this->get(quotePath($links->show($quote)).'x')->assertForbidden();
    $this->get(str_replace("/proposta/{$quote->id}/", '/proposta/'.($quote->id + 1).'/', quotePath($links->show($quote))))->assertForbidden();

    // A draft has never been sent: there is no valid stamp for it.
    $draft = app(QuoteService::class)->revise($quote, $this->owner);
    $this->get(quotePath($links->show($draft)))->assertNotFound();

    $this->travelTo(now()->addDays(11));

    $this->get(quotePath($links->show($quote)))->assertOk()->assertSee('Vencida')->assertDontSee('Aprovar proposta');
    $this->post(quotePath($links->approve($quote)), ['agree' => '1'])->assertRedirect();

    expect($quote->refresh()->status)->toBe(QuoteStatus::Sent)->and($quote->presentedStatus()['key'])->toBe('expired');
});

test('the request page lists its quotes with the WhatsApp link, and another company reaches none of them', function () {
    $quote = sentQuote($this);

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can_create_quote', true)
            ->where('quotes.0.number', 1)
            ->where('quotes.0.status.key', 'sent')
            ->where('quotes.0.total', 'R$ 400,00')
            ->where('quotes.0.can_record_answer', true)
            ->where('quotes.0.whatsapp_url', fn (string $url): bool => str_starts_with($url, 'https://wa.me/5511988887777?text=')));

    $stranger = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => Tenant::factory()->create()->id, 'user_id' => $stranger->id]);

    $this->actingAs($stranger)->get("/propostas/{$quote->id}/editar")->assertNotFound();
    $this->actingAs($stranger)->post("/propostas/{$quote->id}/aprovar")->assertNotFound();
    $this->actingAs($stranger)->get("/solicitacoes/{$this->request->id}/propostas/nova")->assertNotFound();

    expect($quote->refresh()->status)->toBe(QuoteStatus::Sent);
});
