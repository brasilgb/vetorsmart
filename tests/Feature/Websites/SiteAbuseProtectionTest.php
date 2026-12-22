<?php

use App\Models\Segment;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;

/**
 * Protections of the public request form and the visitor assistant against robots and floods from many addresses.
 */
beforeEach(function () {
    Notification::fake();

    $segment = Segment::factory()->create(['name' => 'Climatização', 'slug' => 'climatizacao', 'active' => true]);
    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total', 'slug' => 'clima-total', 'segment_id' => $segment->id]);
    TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $owner->id]);

    $this->actingAs($owner);
    $this->patch('/meu-site/rascunho', ['section' => 'services', 'service_ids' => [], 'show_prices' => true]);
    $this->post('/meu-site/publicar')->assertRedirect('/meu-site');
    auth()->logout();
});

function abuseForm(array $overrides = []): array
{
    return ['name' => 'Ana Lima', 'phone' => '19977776666', 'description' => 'Preciso de manutenção.', 'consent' => '1', 'municipality' => 'Campinas - SP', ...$overrides];
}

test('a form sent seconds after it was shown, or with a forged stamp, is treated as a robot', function () {
    $this->get('/climatizacao/clima-total/solicitar')->assertOk()->assertSee('name="inicio"', false);

    $this->post('/climatizacao/clima-total/solicitar', abuseForm(['inicio' => Crypt::encryptString((string) now()->getTimestamp())]))
        ->assertRedirect()->assertSessionHas('site_request_sent', true);
    $this->post('/climatizacao/clima-total/solicitar', abuseForm(['phone' => '19911112222', 'inicio' => 'forjado']))
        ->assertRedirect()->assertSessionHas('site_request_sent', true);

    expect(ServiceRequest::query()->count())->toBe(0);

    $this->post('/climatizacao/clima-total/solicitar', abuseForm(['phone' => '19933334444', 'inicio' => Crypt::encryptString((string) now()->subSeconds(20)->getTimestamp())]))
        ->assertSessionHasNoErrors();

    expect(ServiceRequest::query()->count())->toBe(1);
});

test('a company site accepts a limited number of requests per hour from all visitors together', function () {
    config(['platform.site_requests_per_hour' => 2]);

    foreach (['10.0.0.1', '10.0.0.2'] as $index => $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/climatizacao/clima-total/solicitar', abuseForm(['phone' => '1997777000'.$index]))->assertRedirect();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.3'])->post('/climatizacao/clima-total/solicitar', abuseForm(['phone' => '19977770009']))->assertStatus(429);

    expect(ServiceRequest::query()->count())->toBe(2);
});

test('new assistant conversations of a site have a ceiling across every visitor', function () {
    config(['assistant.site_conversations_per_hour' => 1]);

    expect($this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('/climatizacao/clima-total/atendimento/conversa')->status())->not->toBe(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->postJson('/climatizacao/clima-total/atendimento/conversa')->assertStatus(429);
});
