<?php

use App\Enums\AppointmentStatus;
use App\Enums\RequestOrigin;
use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\ProfessionalAvailability;
use App\Models\Segment;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/**
 * Choosing a free time in the request form of the public site.
 */
beforeEach(function () {
    Notification::fake();

    $segment = Segment::factory()->create(['name' => 'Climatização', 'slug' => 'climatizacao', 'active' => true]);
    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total', 'slug' => 'clima-total', 'segment_id' => $segment->id]);
    TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $owner->id]);

    $this->service = Service::factory()->fixed('250.00')->create(['tenant_id' => $this->tenant->id, 'name' => 'Instalação de split', 'duration_minutes' => 60]);
    $this->visit = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Reforma', 'duration_minutes' => 60, 'requires_evaluation' => true]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Carlos Técnico']);

    foreach ([$this->service, $this->visit] as $service) {
        $this->professional->services()->attach($service->id, ['tenant_id' => $this->tenant->id]);
    }

    ProfessionalAvailability::create(['tenant_id' => $this->tenant->id, 'professional_id' => $this->professional->id, 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '11:00:00']);

    $this->actingAs($owner);
    $this->patch('/meu-site/rascunho', ['section' => 'services', 'service_ids' => [$this->service->id, $this->visit->id], 'show_prices' => true]);
    $this->post('/meu-site/publicar')->assertRedirect('/meu-site');
    auth()->logout();

    $this->monday = CarbonImmutable::now($this->tenant->timezone)->next(CarbonImmutable::MONDAY);
    $this->travelTo($this->monday->subDays(3)->setTime(12, 0));
});

function slotForm(object $test, array $overrides = []): array
{
    return [
        'name' => 'Maria Souza', 'phone' => '(19) 98888-7777', 'service_id' => $test->service->id,
        'description' => 'Instalar um split de 12 mil BTUs.', 'consent' => '1', 'municipality' => 'Campinas - SP',
        'preferred_date' => $test->monday->format('Y-m-d'), 'preferred_time' => '09:00',
        ...$overrides,
    ];
}

test('the form offers times only for services that can be booked, and the times never reveal the team', function () {
    $this->get('/climatizacao/clima-total/solicitar')->assertOk()
        ->assertSee('data-bookable="'.$this->service->id.'"', false)
        ->assertSee('Escolha um horário');

    $this->getJson('/climatizacao/clima-total/solicitar/horarios?servico='.$this->service->id.'&data='.$this->monday->format('Y-m-d'))
        ->assertOk()
        ->assertExactJson(['times' => ['08:00', '08:30', '09:00', '09:30', '10:00']])
        ->assertDontSee('Carlos');

    $this->getJson('/climatizacao/clima-total/solicitar/horarios?servico='.$this->visit->id.'&data='.$this->monday->format('Y-m-d'))->assertExactJson(['times' => []]);
    $this->getJson('/climatizacao/clima-total/solicitar/horarios?servico='.$this->service->id.'&data='.$this->monday->addDays(40)->format('Y-m-d'))->assertExactJson(['times' => []]);
    $this->getJson('/climatizacao/clima-total/solicitar/horarios?servico='.$this->service->id.'&data=ontem')->assertExactJson(['times' => []]);
});

test('sending with a free time creates the request already booked and confirms the time to the visitor', function () {
    $this->post('/climatizacao/clima-total/solicitar', slotForm($this))->assertRedirect()->assertSessionHasNoErrors();

    $request = ServiceRequest::query()->sole();
    $appointment = Appointment::query()->sole();

    expect($request->origin)->toBe(RequestOrigin::PublicSite)
        ->and($request->status)->toBe(RequestStatus::Scheduled)
        ->and($appointment->status)->toBe(AppointmentStatus::Scheduled)
        ->and($appointment->professional_id)->toBe($this->professional->id)
        ->and($this->tenant->toLocal($appointment->starts_at)->format('Y-m-d H:i'))->toBe($this->monday->format('Y-m-d').' 09:00');

    $this->get('/climatizacao/clima-total/solicitar')->assertSee('Agendamento feito para')->assertSee('às 09:00');

    $this->getJson('/climatizacao/clima-total/solicitar/horarios?servico='.$this->service->id.'&data='.$this->monday->format('Y-m-d'))
        ->assertExactJson(['times' => ['08:00', '10:00']]);
});

test('a time taken in the meantime keeps nothing and asks for another time', function () {
    $this->post('/climatizacao/clima-total/solicitar', slotForm($this, ['phone' => '19977776666']))->assertSessionHasNoErrors();

    $this->post('/climatizacao/clima-total/solicitar', slotForm($this))
        ->assertSessionHasErrors(['preferred_time' => 'Este horário acabou de ser ocupado. Escolha outro horário.']);

    expect(ServiceRequest::query()->count())->toBe(1)->and(Appointment::query()->count())->toBe(1);
});

test('a time for a service that does not offer times, or outside the window, is refused; without a time the form works as before', function () {
    $this->post('/climatizacao/clima-total/solicitar', slotForm($this, ['service_id' => $this->visit->id]))->assertSessionHasErrors('preferred_time');
    $this->post('/climatizacao/clima-total/solicitar', slotForm($this, ['phone' => '19911112222', 'preferred_date' => $this->monday->addDays(60)->format('Y-m-d')]))->assertSessionHasErrors('preferred_time');

    expect(ServiceRequest::query()->count())->toBe(0);

    $this->post('/climatizacao/clima-total/solicitar', slotForm($this, ['phone' => '19933334444', 'preferred_date' => null, 'preferred_time' => null]))->assertSessionHasNoErrors();

    expect(ServiceRequest::query()->sole()->status)->toBe(RequestStatus::Triaged)->and(Appointment::query()->count())->toBe(0);
});
