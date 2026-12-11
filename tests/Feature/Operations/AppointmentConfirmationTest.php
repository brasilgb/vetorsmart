<?php

use App\Enums\AppointmentStatus;
use App\Enums\RequestStatus;
use App\Enums\TenantStatus;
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
use App\Services\OperationalNotifier;
use App\Services\Operations\AppointmentLink;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total']);
    $this->setting = TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria Souza', 'email' => 'maria@example.com', 'whatsapp' => '(11) 98888-7777']);
    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Instalação', 'duration_minutes' => 60]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Carlos']);
    $this->professional->services()->attach($this->service->id, ['tenant_id' => $this->tenant->id]);
    ProfessionalAvailability::create(['tenant_id' => $this->tenant->id, 'professional_id' => $this->professional->id, 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '12:00:00']);

    $this->monday = CarbonImmutable::now($this->tenant->timezone)->next(CarbonImmutable::MONDAY)->setTime(9, 0);
});

/**
 * An appointment booked by the team three days before its start, on next Monday at 9:00.
 */
function bookedAppointment(object $test, ?Customer $customer = null): Appointment
{
    $request = ServiceRequest::factory()->create(['tenant_id' => $test->tenant->id, 'customer_id' => ($customer ?? $test->customer)->id, 'service_id' => $test->service->id, 'status' => RequestStatus::Triaged]);

    $test->travelTo($test->monday->subDays(3));
    $appointment = app(AppointmentScheduler::class)->schedule($request, $test->professional, $test->monday->utc(), $test->owner);
    Notification::fake();

    return $appointment->refresh();
}

function reminderMails(string $email): Closure
{
    return fn (OperationalMail $mail, array $channels, object $notifiable): bool => $notifiable instanceof AnonymousNotifiable
        && array_key_exists($email, (array) $notifiable->routeNotificationFor('mail'))
        && str_starts_with($mail->subjectLine, 'Lembrete:');
}

/**
 * The path of a signed customer link, as the test client requests it.
 */
function linkPath(string $url): string
{
    return str($url)->after((string) config('platform.public_url'))->value();
}

test('the reminder goes out once, inside the window, with the link to confirm or cancel', function () {
    $appointment = bookedAppointment($this);

    $this->travelTo($this->monday->subHours(30));
    $this->artisan('appointments:remind')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travelTo($this->monday->subHours(23));
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 1.')->assertSuccessful();
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.')->assertSuccessful();

    Notification::assertSentOnDemandTimes(OperationalMail::class, 1);
    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail, array $channels, object $notifiable): bool => reminderMails('maria@example.com')($mail, $channels, $notifiable)
        && $mail->actionText === 'Confirmar presença'
        && str_contains((string) $mail->actionUrl, "/agendamento/{$appointment->id}/"));

    expect($appointment->refresh()->reminder_sent_at)->not->toBeNull()
        ->and($appointment->customerConfirmation())->toBe(['key' => 'reminded', 'label' => 'Lembrete enviado, sem resposta']);
});

test('no reminder for an appointment too close, just booked, cancelled, of a suspended company or of a customer the company does not e-mail', function () {
    $appointment = bookedAppointment($this);

    // Less than two hours before the start: there is no time left to free the slot.
    $this->travelTo($this->monday->subMinutes(90));
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    // Booked a moment ago: the confirmation e-mail has just gone out.
    $this->travelTo($this->monday->subHours(20));
    $appointment->forceFill(['updated_at' => now()])->save();
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    $this->travelTo($this->monday->subHours(12));

    $this->customer->forceFill(['email' => null])->save();
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    $this->customer->forceFill(['email' => 'maria@example.com'])->save();
    $this->setting->forceFill(['settings' => [OperationalNotifier::CUSTOMER_EMAILS_SETTING => false]])->save();
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    $this->setting->forceFill(['settings' => []])->save();
    $this->tenant->forceFill(['status' => TenantStatus::Suspended])->save();
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    $this->tenant->forceFill(['status' => TenantStatus::Active])->save();
    app(AppointmentScheduler::class)->cancel($appointment, 'Cliente desistiu', $this->owner);
    $this->artisan('appointments:remind')->expectsOutput('Lembretes enviados: 0.');

    expect($appointment->refresh()->reminder_sent_at)->toBeNull();
});

test('the customer confirms through the signed link once, and the team is told once', function () {
    $appointment = bookedAppointment($this);
    $this->travelTo($this->monday->subHours(20));
    $links = app(AppointmentLink::class);

    $this->get(linkPath($links->show($appointment)))
        ->assertOk()
        ->assertSee('Confirme seu atendimento')
        ->assertSee('Instalação')
        ->assertSee('09:00')
        ->assertSee('Carlos')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    $this->post(linkPath($links->confirm($appointment)))->assertRedirect($links->show($appointment));
    $this->post(linkPath($links->confirm($appointment)))->assertRedirect($links->show($appointment));

    $appointment->refresh();
    $notices = TenantNotification::query()->forTenant($this->tenant)->where('title', 'like', 'Maria Souza confirmou%')->get();

    expect($appointment->customer_confirmed_at)->not->toBeNull()
        ->and($appointment->status)->toBe(AppointmentStatus::Scheduled)
        ->and($appointment->serviceRequest->status)->toBe(RequestStatus::Scheduled)
        ->and($notices)->toHaveCount(1);

    $this->get(linkPath($links->show($appointment)))->assertOk()->assertSee('Presença confirmada');
});

test('the customer cancels through the link: the slot is freed, the request goes back to triage and the team is told', function () {
    $appointment = bookedAppointment($this);
    $this->travelTo($this->monday->subHours(20));
    $links = app(AppointmentLink::class);

    $this->post(linkPath($links->cancel($appointment)), ['reason' => 'Vou viajar'])->assertRedirect($links->show($appointment));

    $appointment->refresh();
    $request = $appointment->serviceRequest;

    expect($appointment->status)->toBe(AppointmentStatus::Cancelled)
        ->and($appointment->cancelled_by_user_id)->toBeNull()
        ->and($appointment->cancelling_reason)->toBe('Vou viajar')
        ->and($request->status)->toBe(RequestStatus::Triaged)
        ->and($request->events()->pluck('note')->last())->toContain('Agendamento cancelado pelo cliente')
        ->and(TenantNotification::query()->forTenant($this->tenant)->where('title', 'like', 'Agendamento cancelado%')->exists())->toBeTrue();

    // Nothing left to answer: the page shows the cancellation and a new confirmation is refused.
    $this->get(linkPath($links->show($appointment)))->assertOk()->assertSee('Agendamento cancelado')->assertDontSee('Confirmar presença');
    $this->post(linkPath($links->confirm($appointment)))->assertRedirect();
    expect($appointment->refresh()->customer_confirmed_at)->toBeNull();
});

test('a tampered, expired or rescheduled link never reaches the appointment', function () {
    $appointment = bookedAppointment($this);
    $this->travelTo($this->monday->subHours(20));
    $links = app(AppointmentLink::class);
    $old = linkPath($links->show($appointment));
    $oldConfirm = linkPath($links->confirm($appointment));

    $this->get(str_replace("/agendamento/{$appointment->id}/", '/agendamento/'.($appointment->id + 1).'/', $old))->assertForbidden();
    $this->get($old.'x')->assertForbidden();

    // A new time invalidates the earlier links and the earlier answer.
    $appointment->forceFill(['customer_confirmed_at' => now(), 'reminder_sent_at' => now()])->save();
    $moved = app(AppointmentScheduler::class)->reschedule($appointment, $this->monday->addHour()->utc(), $this->owner);

    expect($moved->customer_confirmed_at)->toBeNull()->and($moved->reminder_sent_at)->toBeNull();
    $this->get($old)->assertNotFound()->assertSee('Este link não é mais válido');
    $this->post($oldConfirm)->assertNotFound();
    $this->get(linkPath($links->show($moved)))->assertOk()->assertSee('10:00');

    // After the start the link has expired.
    $this->travelTo($this->monday->addHours(2));
    $this->get(linkPath($links->show($moved)))->assertForbidden();
});

test('the panel shows the customer answer, the WhatsApp reminder and the link, only of its own company', function () {
    $appointment = bookedAppointment($this);
    $this->travelTo($this->monday->subHours(20));
    $appointment->forceFill(['customer_confirmed_at' => now()])->save();

    $props = $this->actingAs($this->owner)->get("/solicitacoes/{$appointment->service_request_id}")->assertOk()->viewData('page')['props'];
    $row = $props['appointments'][0];

    expect($row['confirmation'])->toBe(['key' => 'confirmed', 'label' => 'Cliente confirmou'])
        ->and($row['customer_link'])->toContain("/agendamento/{$appointment->id}/")
        ->and($row['whatsapp_url'])->toStartWith('https://wa.me/5511988887777?text=')
        ->and(rawurldecode((string) $row['whatsapp_url']))->toContain('Clima Total Ltda')->toContain($row['customer_link']);

    $agenda = $this->actingAs($this->owner)->get('/agenda?view=day&date='.$this->monday->format('Y-m-d'))->assertOk()->viewData('page')['props'];

    expect($agenda['appointments'][0]['confirmation'])->toBe(['key' => 'confirmed', 'label' => 'Cliente confirmou']);

    // Another company never sees it.
    $stranger = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => Tenant::factory()->create()->id, 'user_id' => $stranger->id]);
    $this->actingAs($stranger)->get("/solicitacoes/{$appointment->service_request_id}")->assertNotFound();
});
