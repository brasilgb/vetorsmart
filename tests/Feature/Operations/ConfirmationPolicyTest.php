<?php

use App\Enums\AppointmentStatus;
use App\Enums\ConfirmationPolicy;
use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailability;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantNotification;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\OperationalMail;
use App\Services\AppointmentScheduler;
use App\Services\Operations\AppointmentConfirmation;
use App\Services\Operations\AppointmentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total']);
    $this->setting = TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria Souza', 'email' => 'maria@example.com']);
    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Instalação', 'duration_minutes' => 60]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->professional->services()->attach($this->service->id, ['tenant_id' => $this->tenant->id]);
    ProfessionalAvailability::create(['tenant_id' => $this->tenant->id, 'professional_id' => $this->professional->id, 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '12:00:00']);

    $this->monday = CarbonImmutable::now($this->tenant->timezone)->next(CarbonImmutable::MONDAY)->setTime(9, 0);
    $this->travelTo($this->monday->subDays(3));
});

function setConfirmationPolicy(object $test, ConfirmationPolicy $policy): void
{
    $test->setting->forceFill(['confirmation_policy' => $policy])->save();
}

/**
 * A booking made by the customer (no actor, as from the site or the assistant) or by the team.
 */
function bookBy(object $test, ?User $actor): Appointment
{
    $request = ServiceRequest::factory()->create(['tenant_id' => $test->tenant->id, 'customer_id' => $test->customer->id, 'service_id' => $test->service->id, 'status' => RequestStatus::Triaged]);

    return app(AppointmentScheduler::class)->schedule($request, $test->professional, $test->monday->utc(), $actor)->refresh();
}

function customerMail(string $subjectStart): Closure
{
    return fn (OperationalMail $mail): bool => str_starts_with($mail->subjectLine, $subjectStart);
}

test('existing companies keep working as "the customer confirms"', function () {
    expect(TenantSetting::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->refresh()->confirmation_policy)->toBe(ConfirmationPolicy::CustomerConfirmation);

    $appointment = bookBy($this, null);

    expect($appointment->awaiting_team_at)->toBeNull()
        ->and($appointment->customerConfirmation(ConfirmationPolicy::CustomerConfirmation)['key'])->toBe('pending');

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail): bool => str_starts_with($mail->subjectLine, 'Agendamento confirmado') && $mail->actionText === 'Confirmar presença ou cancelar');
});

test('with team confirmation a customer booking holds the time until the team confirms it', function () {
    setConfirmationPolicy($this, ConfirmationPolicy::Manual);

    $appointment = bookBy($this, null);

    expect($appointment->awaitsTeam())->toBeTrue()
        ->and($appointment->status)->toBe(AppointmentStatus::Scheduled)
        ->and(TenantNotification::query()->forTenant($this->tenant)->pluck('title')->all())->toContain('Agendamento de '.$this->monday->format('d/m/Y').' às 09:00 aguardando sua confirmação');

    Notification::assertSentOnDemand(OperationalMail::class, customerMail('Pedido de horário recebido'));
    expect(fn () => Notification::assertSentOnDemand(OperationalMail::class, customerMail('Agendamento confirmado')))->toThrow(ExpectationFailedException::class);

    // The time stays taken while it waits.
    expect(app(AppointmentScheduler::class)->availableSlots($this->professional, $this->service, $this->tenant->startOfLocalDay($this->monday->format('Y-m-d'))))->not->toContain('09:00');

    // The customer cannot confirm presence before the company; no reminder goes out meanwhile.
    expect(fn () => app(AppointmentConfirmation::class)->confirm($appointment))->toThrow(ValidationException::class);
    $this->travelTo($this->monday->subHours(20));
    expect(app(AppointmentConfirmation::class)->sendDueReminders(24))->toBe(0);

    $this->get(str(app(AppointmentLink::class)->show($appointment))->after((string) config('platform.public_url'))->value())
        ->assertOk()->assertSee('aguarda a confirmação da empresa')->assertDontSee('Confirmar presença');

    $this->actingAs($this->owner)->get("/solicitacoes/{$appointment->service_request_id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('appointments.0.can_team_confirm', true)->where('appointments.0.confirmation.key', 'awaiting_team'));

    Notification::fake();
    $this->actingAs($this->owner)->post("/solicitacoes/{$appointment->service_request_id}/agendamentos/{$appointment->id}/confirmar")->assertRedirect();

    expect($appointment->refresh()->awaiting_team_at)->toBeNull();
    Notification::assertSentOnDemand(OperationalMail::class, customerMail('Agendamento confirmado'));
});

test('with team confirmation the team refuses a customer booking and the time is freed', function () {
    setConfirmationPolicy($this, ConfirmationPolicy::Manual);
    $appointment = bookBy($this, null);

    $this->actingAs($this->owner)->post("/solicitacoes/{$appointment->service_request_id}/agendamentos/{$appointment->id}/recusar")->assertRedirect();

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and($appointment->cancelling_reason)->toBe('Horário não confirmado pela empresa.')
        ->and($appointment->serviceRequest->status)->toBe(RequestStatus::Triaged);

    $confirmed = bookBy($this, $this->owner);
    $this->actingAs($this->owner)->post("/solicitacoes/{$confirmed->service_request_id}/agendamentos/{$confirmed->id}/recusar")->assertSessionHasErrors('appointment');
});

test('with team confirmation a booking made by the team is final', function () {
    setConfirmationPolicy($this, ConfirmationPolicy::Manual);

    expect(bookBy($this, $this->owner)->awaiting_team_at)->toBeNull();

    Notification::assertSentOnDemand(OperationalMail::class, customerMail('Agendamento confirmado'));
});

test('without confirmation the customer only gets the option to cancel and the panel shows no answer to wait for', function () {
    setConfirmationPolicy($this, ConfirmationPolicy::None);

    $appointment = bookBy($this, null);

    expect($appointment->awaiting_team_at)->toBeNull()
        ->and($appointment->customerConfirmation(ConfirmationPolicy::None))->toBeNull();

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail): bool => str_starts_with($mail->subjectLine, 'Agendamento confirmado') && $mail->actionText === 'Ver ou cancelar agendamento');

    $this->get(str(app(AppointmentLink::class)->show($appointment))->after((string) config('platform.public_url'))->value())
        ->assertOk()->assertSee('Seu agendamento está confirmado')->assertDontSee('Confirmar presença')->assertSee('Cancelar agendamento');
});
