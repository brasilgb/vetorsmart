<?php

use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailability;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AppointmentScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create();
    $this->setting = TenantSetting::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'duration_minutes' => 60]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->professional->services()->attach($this->service->id, ['tenant_id' => $this->tenant->id]);
    ProfessionalAvailability::create(['tenant_id' => $this->tenant->id, 'professional_id' => $this->professional->id, 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '13:00:00']);

    $this->monday = CarbonImmutable::now($this->tenant->timezone)->next(CarbonImmutable::MONDAY);
    $this->travelTo($this->monday->subDays(3));
});

function bufferBooking(object $test, string $time): TestResponse
{
    $request = ServiceRequest::factory()->create([
        'tenant_id' => $test->tenant->id,
        'customer_id' => Customer::factory()->create(['tenant_id' => $test->tenant->id])->id,
        'service_id' => $test->service->id,
        'status' => RequestStatus::Triaged,
    ]);

    return $test->actingAs($test->owner)->post("/solicitacoes/{$request->id}/agendar", [
        'professional_id' => $test->professional->id,
        'starts_at' => $test->monday->format('Y-m-d').' '.$time,
    ]);
}

test('the company sets the travel buffer in steps of five minutes up to two hours', function () {
    $this->actingAs($this->owner)->patch('/configuracoes', ['travel_buffer_minutes' => 7])->assertSessionHasErrors('travel_buffer_minutes');
    $this->actingAs($this->owner)->patch('/configuracoes', ['travel_buffer_minutes' => 150])->assertSessionHasErrors('travel_buffer_minutes');
    $this->actingAs($this->owner)->patch('/configuracoes', ['travel_buffer_minutes' => '30'])->assertSessionHasNoErrors();

    expect($this->setting->refresh()->travelBufferMinutes())->toBe(30);

    $this->actingAs($this->owner)->get('/configuracoes')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('settings.travel_buffer_minutes', 30));
});

test('without a buffer appointments follow each other directly', function () {
    bufferBooking($this, '09:00')->assertSessionHasNoErrors();
    bufferBooking($this, '10:00')->assertSessionHasNoErrors();

    expect(Appointment::query()->count())->toBe(2);
});

test('with a buffer the booking and the free slots keep the travel time around other appointments', function () {
    $this->setting->forceFill(['settings' => [...($this->setting->settings ?? []), TenantSetting::TRAVEL_BUFFER_SETTING => 30]])->save();

    bufferBooking($this, '09:00')->assertSessionHasNoErrors();
    bufferBooking($this, '10:00')->assertSessionHasErrors(['starts_at' => 'O profissional precisa de 30 minutos de deslocamento entre um agendamento e outro.']);
    bufferBooking($this, '08:00')->assertSessionHasErrors('starts_at');
    bufferBooking($this, '10:30')->assertSessionHasNoErrors();

    $slots = app(AppointmentScheduler::class)->availableSlots($this->professional, $this->service, $this->tenant->startOfLocalDay($this->monday->format('Y-m-d')));

    expect($slots)->not->toContain('10:00')
        ->not->toContain('11:30')
        ->toContain('12:00')
        ->and(Appointment::query()->count())->toBe(2);
});
