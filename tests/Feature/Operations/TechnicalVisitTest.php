<?php

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\QuoteStatus;
use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailability;
use App\Models\Quote;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\OperationalMail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total']);
    TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'maria@example.com']);
    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Reforma elétrica', 'duration_minutes' => 240, 'requires_evaluation' => true]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->professional->services()->attach($this->service->id, ['tenant_id' => $this->tenant->id]);
    ProfessionalAvailability::create(['tenant_id' => $this->tenant->id, 'professional_id' => $this->professional->id, 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '18:00:00']);

    $this->request = ServiceRequest::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'service_id' => $this->service->id, 'status' => RequestStatus::Triaged]);
    $this->monday = CarbonImmutable::now($this->tenant->timezone)->next(CarbonImmutable::MONDAY);
    $this->travelTo($this->monday->subDays(3));
});

function bookAt(object $test, int $hour, ?string $kind = null): TestResponse
{
    return $test->actingAs($test->owner)->post("/solicitacoes/{$test->request->id}/agendar", array_filter([
        'professional_id' => $test->professional->id,
        'starts_at' => $test->monday->setTime($hour, 0)->format('Y-m-d H:i'),
        'kind' => $kind,
    ]));
}

test('a service that requires evaluation is booked as a one-hour technical visit and its service is refused before an approved quote', function () {
    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('suggested_kind', 'evaluation')->where('requires_evaluation', true));

    bookAt($this, 9, 'service')->assertSessionHasErrors('kind');
    expect(Appointment::query()->count())->toBe(0);

    bookAt($this, 9)->assertSessionHasNoErrors();
    $visit = Appointment::query()->sole();

    expect($visit->kind)->toBe(AppointmentKind::Evaluation)
        ->and($visit->ends_at->diffInMinutes($visit->starts_at, true))->toEqual(60)
        ->and($this->request->refresh()->status)->toBe(RequestStatus::Scheduled)
        ->and($this->request->events()->pluck('note')->last())->toStartWith('Visita técnica agendada para');

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail): bool => str_contains(implode(' ', $mail->lines), 'Visita técnica · Reforma elétrica'));
});

test('the visit is recorded with its findings, never started as the service, and the request goes back to triage for the quote', function () {
    bookAt($this, 9);
    $visit = Appointment::query()->sole();

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('request.can_start', false)->where('appointments.0.can_complete_visit', true));
    $this->actingAs($this->owner)->post("/solicitacoes/{$this->request->id}/iniciar")->assertSessionHasErrors('status');

    $url = "/solicitacoes/{$this->request->id}/visitas/{$visit->id}/concluir";
    $this->actingAs($this->owner)->post($url, ['findings' => ''])->assertSessionHasErrors('findings');
    $this->actingAs($this->owner)->post($url, ['findings' => 'Quadro antigo, trocar 6 disjuntores.'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post($url, ['findings' => 'De novo'])->assertSessionHasErrors('visit');

    expect($visit->refresh()->status)->toBe(AppointmentStatus::Completed)
        ->and($visit->visit_findings)->toBe('Quadro antigo, trocar 6 disjuntores.')
        ->and($this->request->refresh()->status)->toBe(RequestStatus::Triaged)
        ->and($this->request->events()->pluck('note')->last())->toBe('Visita técnica realizada: Quadro antigo, trocar 6 disjuntores.');
});

test('long findings are kept whole on the visit and shortened in the history', function () {
    bookAt($this, 9);
    $visit = Appointment::query()->sole();
    $findings = str_repeat('Fiação antiga. ', 120).'Fim';

    $this->actingAs($this->owner)->post("/solicitacoes/{$this->request->id}/visitas/{$visit->id}/concluir", ['findings' => $findings])->assertSessionHasNoErrors()->assertRedirect();

    expect($visit->refresh()->visit_findings)->toBe($findings)
        ->and(mb_strlen((string) $this->request->events()->pluck('note')->last()))->toBeLessThanOrEqual(500);
});

test('after the quote is approved the service itself is booked with its own duration', function () {
    Quote::factory()->create(['tenant_id' => $this->tenant->id, 'service_request_id' => $this->request->id, 'status' => QuoteStatus::Approved]);

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('suggested_kind', 'service'));

    bookAt($this, 9)->assertSessionHasNoErrors();
    $appointment = Appointment::query()->sole();

    expect($appointment->kind)->toBe(AppointmentKind::Service)
        ->and($appointment->ends_at->diffInMinutes($appointment->starts_at, true))->toEqual(240);
});

test('a visit of another company is not reachable', function () {
    bookAt($this, 9);
    $visit = Appointment::query()->sole();

    $stranger = User::factory()->create();
    $other = Tenant::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $other->id, 'user_id' => $stranger->id]);

    $this->actingAs($stranger)->post("/solicitacoes/{$this->request->id}/visitas/{$visit->id}/concluir", ['findings' => 'Tentativa externa'])->assertNotFound();

    expect($visit->refresh()->status)->toBe(AppointmentStatus::Scheduled);
});
