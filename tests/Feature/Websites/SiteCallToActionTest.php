<?php

use App\Enums\RequestOrigin;
use App\Models\Segment;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\Notification;

/**
 * The two buttons of the public site: "Solicitar orçamento" opens the company's own request form (with the service of the
 * card already chosen), and "Falar no WhatsApp" opens the conversation with the company's number and a suggested message.
 */

/**
 * Publish the site of a company with the given WhatsApp, as its owner. Returns the owner.
 */
function publishCtaSite(Tenant $tenant, array $serviceIds, ?string $whatsapp): User
{
    TenantSetting::query()->where('tenant_id', $tenant->id)->update(['whatsapp' => $whatsapp]);
    $owner = User::query()->whereHas('memberships', fn ($query) => $query->where('tenant_id', $tenant->id))->firstOrFail();

    test()->actingAs($owner);
    test()->patch('/meu-site/rascunho', ['section' => 'services', 'service_ids' => $serviceIds, 'show_prices' => true]);
    test()->post('/meu-site/publicar')->assertRedirect('/meu-site');
    auth()->logout();

    return $owner;
}

/**
 * The href of every link whose text starts with the given label.
 *
 * @return list<string>
 */
function ctaHrefs(string $html, string $label): array
{
    preg_match_all('/<a [^>]*href="([^"]*)"[^>]*>\s*'.preg_quote($label, '/').'/u', $html, $matches);

    return array_map(fn (string $href): string => html_entity_decode($href), $matches[1]);
}

beforeEach(function () {
    Notification::fake();

    $segment = Segment::factory()->create(['name' => 'Climatização', 'slug' => 'climatizacao', 'active' => true]);
    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total', 'slug' => 'clima-total', 'segment_id' => $segment->id]);
    TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => User::factory()->create()->id]);
    $this->service = Service::factory()->fixed('250.00')->create(['tenant_id' => $this->tenant->id, 'name' => 'Instalação de split']);
    $this->other = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Limpeza de split']);

    $otherTenant = Tenant::factory()->create(['name' => 'Outra Empresa', 'slug' => 'outra-empresa', 'segment_id' => $segment->id]);
    $this->foreignService = Service::factory()->create(['tenant_id' => $otherTenant->id, 'name' => 'Serviço da outra empresa']);
});

test('every "Solicitar orçamento" opens the company form, and the card button pre-selects its service', function () {
    publishCtaSite($this->tenant, [$this->service->id, $this->other->id], '(51) 99999-0000');

    $hrefs = ctaHrefs($this->get('/climatizacao/clima-total')->assertOk()->getContent(), 'Solicitar orçamento');
    $form = config('platform.public_url').'/climatizacao/clima-total/solicitar';

    // Header, main section, one per service card and the footer.
    expect($hrefs)->toBe([$form, $form, $form.'?servico='.$this->service->id, $form.'?servico='.$this->other->id, $form]);

    $this->get('/climatizacao/clima-total/solicitar?servico='.$this->other->id)->assertOk()
        ->assertSee('action="'.$form.'"', false)
        ->assertSee('value="'.$this->other->id.'" selected', false);
});

test('the form sent from the site creates the request for the company of the site, with the chosen service', function () {
    publishCtaSite($this->tenant, [$this->service->id], null);

    $this->post('/climatizacao/clima-total/solicitar', [
        'name' => 'Maria Souza', 'phone' => '(19) 98888-7777', 'service_id' => $this->service->id,
        'description' => 'Instalar um split de 12 mil BTUs.', 'consent' => '1', 'municipality' => 'Campinas - SP',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $request = ServiceRequest::query()->sole();

    expect($request->tenant_id)->toBe($this->tenant->id)
        ->and($request->origin)->toBe(RequestOrigin::PublicSite)
        ->and($request->service_id)->toBe($this->service->id);
});

test('a service of another company is neither pre-selected nor attached to the request', function () {
    publishCtaSite($this->tenant, [$this->service->id], null);

    $this->get('/climatizacao/clima-total/solicitar?servico='.$this->foreignService->id)->assertOk()
        ->assertDontSee('value="'.$this->foreignService->id.'" selected', false)
        ->assertDontSee('Serviço da outra empresa');

    $this->post('/climatizacao/clima-total/solicitar', [
        'name' => 'Maria Souza', 'phone' => '(19) 98888-7777', 'service_id' => $this->foreignService->id,
        'description' => 'Preciso de um orçamento.', 'consent' => '1', 'municipality' => 'Campinas - SP',
    ])->assertRedirect();

    $request = ServiceRequest::query()->sole();

    expect($request->tenant_id)->toBe($this->tenant->id)
        ->and($request->service_id)->toBeNull()
        ->and($request->description)->not->toContain('Serviço da outra empresa');
});

test('"Falar no WhatsApp" opens the conversation with the full number and the suggested message', function () {
    publishCtaSite($this->tenant, [$this->service->id], '(51) 99999-0000');

    $html = $this->get('/climatizacao/clima-total')->assertOk()->getContent();
    $hero = ctaHrefs($html, 'Falar no WhatsApp');
    $footer = ctaHrefs($html, 'WhatsApp: (51) 99999-0000');

    expect($hero)->toHaveCount(1)
        ->and($footer)->toBe($hero)
        ->and(strtok($hero[0], '?'))->toBe('https://wa.me/5551999990000');

    parse_str((string) parse_url($hero[0], PHP_URL_QUERY), $query);
    expect($query['text'])->toBe('Olá! Gostaria de agendar uma visita para orçamento. Quais horários estão disponíveis?');
});

test('a valid international number is kept as it is', function () {
    publishCtaSite($this->tenant, [$this->service->id], '+1 (415) 555-0100');

    $hero = ctaHrefs($this->get('/climatizacao/clima-total')->getContent(), 'Falar no WhatsApp');

    expect(strtok($hero[0], '?'))->toBe('https://wa.me/14155550100');
});

test('without a usable WhatsApp the button is left out and the form stays available', function (?string $whatsapp) {
    publishCtaSite($this->tenant, [$this->service->id], $whatsapp);

    $html = $this->get('/climatizacao/clima-total')->assertOk()->getContent();

    expect(ctaHrefs($html, 'Falar no WhatsApp'))->toBe([])
        ->and($html)->not->toContain('wa.me')
        ->and(ctaHrefs($html, 'Solicitar orçamento'))->not->toBe([]);
})->with([
    'sem número' => [null],
    'número inválido' => ['12345'],
]);

test('in the Meu Site preview the button opens the real form once the site is online', function () {
    $owner = User::query()->whereHas('memberships', fn ($query) => $query->where('tenant_id', $this->tenant->id))->firstOrFail();

    // Never published: there is no public form yet.
    expect(ctaHrefs($this->actingAs($owner)->get('/meu-site/previa')->assertOk()->getContent(), 'Solicitar orçamento'))->each->toBe('#');

    publishCtaSite($this->tenant, [$this->service->id], null);

    $hrefs = ctaHrefs($this->actingAs($owner)->get('/meu-site/previa')->getContent(), 'Solicitar orçamento');
    $form = config('platform.public_url').'/climatizacao/clima-total/solicitar';

    expect($hrefs[0])->toBe($form)
        ->and($hrefs)->toContain($form.'?servico='.$this->service->id);
});

test('the WhatsApp number is turned into the international form wa.me expects', function (?string $number, ?string $expected) {
    expect(WhatsApp::number($number))->toBe($expected);
})->with([
    'celular com DDD' => ['(51) 99999-0000', '5551999990000'],
    'fixo com DDD' => ['51 3000-0101', '555130000101'],
    'já com 55' => ['55 51 99999-0000', '5551999990000'],
    'com +55' => ['+55 (51) 99999-0000', '5551999990000'],
    'com 0 de longa distância' => ['051 99999-0000', '5551999990000'],
    'DDD 55 sem DDI' => ['(55) 99999-0000', '5555999990000'],
    'internacional com +' => ['+1 415 555 0100', '14155550100'],
    'internacional com 00' => ['00 351 912 345 678', '351912345678'],
    'sem DDD' => ['99999-0000', null],
    '+55 sem DDD' => ['+55 99999-0000', null],
    'curto demais' => ['+12 345', null],
    'vazio' => ['', null],
    'ausente' => [null, null],
]);
