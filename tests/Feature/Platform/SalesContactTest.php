<?php

use App\Jobs\SendSalesContactToCrm;
use App\Models\SalesContact;
use App\Models\User;
use App\Services\SalesCrm;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function salesContactPayload(array $overrides = []): array
{
    return ['name' => 'João', 'email' => 'joao@exemplo.test', 'phone' => '(11) 97777-6666', 'company_name' => 'Oficina', 'message' => 'Quero conhecer.', ...$overrides];
}

test('the landing page contact reaches the CRM once and survives an outage', function () {
    config(['services.vetorleads.url' => 'https://crm.example', 'services.vetorleads.token' => 'segredo']);
    Http::fakeSequence('crm.example/*')->push(['message' => 'fora'], 503)->push(['result' => 'created'], 201);
    Queue::fake();

    $this->post('/contato', salesContactPayload())->assertSessionHasNoErrors()->assertRedirect();
    $contact = SalesContact::query()->sole();
    Queue::assertPushed(SendSalesContactToCrm::class, 1);

    $job = new SendSalesContactToCrm($contact->id);
    expect(fn () => $job->handle(app(SalesCrm::class)))->toThrow(RequestException::class);
    $job->handle(app(SalesCrm::class));
    $job->handle(app(SalesCrm::class));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->url() === 'https://crm.example/api/leads/forms'
        && $request->hasHeader('Authorization', 'Bearer segredo')
        && $request['product'] === 'vetorsmart'
        && $request['whatsapp'] === '11977776666'
        && str_starts_with($request['external_id'], "vetorsmart-{$contact->id}-"));
    expect($contact->refresh()->crm_sent_at)->not->toBeNull();
});

test('a refused contact is shown in the RootAdmin and retried only while recent', function () {
    config(['services.vetorleads.url' => 'https://crm.example', 'services.vetorleads.token' => 'errado']);
    Http::fake(['crm.example/*' => Http::response(['message' => 'Unauthenticated.'], 401)]);
    $contact = SalesContact::create(salesContactPayload(['phone' => '123']));
    SendSalesContactToCrm::dispatch($contact->id);

    expect($contact->refresh()->crm_error)->toContain('token')->and($contact->crm_sent_at)->toBeNull();
    $this->actingAs(User::factory()->rootAdmin()->create())->get('/rootadmin/contatos')->assertOk()
        ->assertInertia(fn ($page) => $page->component('rootadmin/sales-contacts/index')->where('contacts.data.0.crm_error', $contact->crm_error));
    $this->actingAs(User::factory()->create())->get('/rootadmin/contatos')->assertForbidden();

    Queue::fake();
    $this->travel(2)->hours();
    $this->artisan('sales:send-contacts')->assertSuccessful();
    Queue::assertPushed(SendSalesContactToCrm::class, 1);
    $this->travel(8)->days();
    $this->artisan('sales:send-contacts')->assertSuccessful();
    Queue::assertPushed(SendSalesContactToCrm::class, 1);
});

test('the form validates, rejects robots and limits repeated sends', function () {
    config(['services.vetorleads.url' => null, 'services.vetorleads.token' => null]);
    Http::fake();
    $this->post('/contato', ['email' => 'x'])->assertSessionHasErrors(['name', 'email', 'message']);
    $this->post('/contato', salesContactPayload(['website' => 'http://spam']))->assertSessionHasErrors('website');
    $this->post('/contato', salesContactPayload())->assertSessionHasNoErrors();
    $this->post('/contato', salesContactPayload());
    $this->post('/contato', salesContactPayload());
    $this->post('/contato', salesContactPayload())->assertTooManyRequests();

    // Without configuration the contact is only stored.
    Http::assertNothingSent();
    expect(SalesContact::query()->count())->toBe(3);
});

test('the chat loads only on the landing page and only its origin is allowed by the policy', function () {
    config(['csp.mode' => 'enforce', 'services.vetorchat.widget_key' => null, 'services.vetorchat.script_url' => 'https://crm.example/widget.js']);
    $this->get('/')->assertInertia(fn ($page) => $page->where('chat', null));

    config(['services.vetorchat.widget_key' => str_repeat('a', 48)]);
    $response = $this->get('/')->assertInertia(fn ($page) => $page->where('chat.script_url', 'https://crm.example/widget.js'));
    expect($response->headers->get('Content-Security-Policy'))->toMatch('#script-src [^;]*https://crm\.example#')->toMatch('#connect-src [^;]*https://crm\.example#');

    $panel = $this->actingAs(User::factory()->rootAdmin()->create())->get('/rootadmin');
    expect($panel->headers->get('Content-Security-Policy'))->not->toContain('crm.example');

    config(['services.vetorchat.widget_key' => 'chave-errada']);
    $this->get('/')->assertInertia(fn ($page) => $page->where('chat', null));
});

test('contacts past the retention period are removed only when the deletion is on', function () {
    $this->travelTo(now()->subMonths(13), fn () => SalesContact::create(salesContactPayload(['email' => 'antigo@exemplo.test'])));
    $this->travelTo(now()->subMonths(11), fn () => SalesContact::create(salesContactPayload()));

    config(['platform.sales_contacts.retention_deletion_enabled' => false]);
    $this->artisan('sales:purge-contacts')->expectsOutputToContain('1 contato(s)')->assertSuccessful();
    $this->artisan('sales:purge-contacts --execute')->assertFailed();
    expect(SalesContact::query()->count())->toBe(2);

    config(['platform.sales_contacts.retention_deletion_enabled' => true]);
    $this->artisan('sales:purge-contacts --execute')->assertSuccessful();
    expect(SalesContact::query()->pluck('email')->all())->toBe(['joao@exemplo.test']);
});
