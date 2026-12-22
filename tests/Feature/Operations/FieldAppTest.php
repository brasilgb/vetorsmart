<?php

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\MembershipStatus;
use App\Enums\RequestStatus;
use App\Enums\TenantRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\FieldCheck;
use App\Models\Plan;
use App\Models\Professional;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantNotification;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AppointmentScheduler;
use App\Services\OperationalNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'America/Sao_Paulo'));

    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $this->worker = User::factory()->create();
    $this->membership = TenantUser::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->worker->id, 'role' => TenantRole::Field]);
    $this->professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->professional->forceFill(['user_id' => $this->worker->id])->save();

    $this->service = Service::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Troca de disjuntor', 'duration_minutes' => 60]);
    $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria', 'email' => null, 'address' => 'Rua A, 10', 'city' => 'Santos', 'state' => 'SP', 'phone' => '13999990000']);
});

function fieldAppointment(object $test, string $at = '2026-12-22 11:00', array $attributes = [], RequestStatus $status = RequestStatus::Scheduled): Appointment
{
    $request = ServiceRequest::factory()->create(['tenant_id' => $test->tenant->id, 'customer_id' => $test->customer->id, 'service_id' => $test->service->id, 'status' => $status]);
    $starts = CarbonImmutable::parse($at, 'America/Sao_Paulo')->utc();

    return Appointment::factory()->create(['tenant_id' => $test->tenant->id, 'service_request_id' => $request->id, 'professional_id' => $test->professional->id, 'starts_at' => $starts, 'ends_at' => $starts->addHour(), ...$attributes]);
}

function sendCheck(object $test, Appointment $appointment, string $type, array $data = [], ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->worker)->postJson("/campo/atendimentos/{$appointment->id}/registros", [
        'client_uuid' => (string) Str::uuid(),
        'type' => $type,
        'occurred_at' => now()->toIso8601String(),
        'sent_at' => now()->toIso8601String(),
        ...$data,
    ]);
}

test('a field professional reaches no company route other than the field app', function () {
    $checked = 0;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('tenant.resolve', $route->gatherMiddleware(), true) || str_starts_with((string) $route->getName(), 'field.')) {
            continue;
        }

        $method = $route->methods()[0];
        $uri = '/'.preg_replace('/\{[^}]+\}/', '1', str_replace(['{file}', '{kind}'], ['logo-'.str_repeat('a', 40).'.webp', 'logo'], $route->uri()));
        // The request limits of some routes are not what is being checked here.
        $response = $this->withoutMiddleware(ThrottleRequests::class)->actingAs($this->worker)->call($method, $uri);

        // 404 when the route looks its record up before the company is known.
        expect($response->status())->toBeIn($method === 'GET' ? [302, 404] : [403, 404], "{$method} {$uri}");

        if ($response->isRedirect()) {
            $response->assertRedirect(route('field.show'));
        }

        expect($this->actingAs($this->worker)->json($method, $uri)->status())->toBeIn([403, 404], "{$method} {$uri} (JSON)");
        $checked++;
    }

    expect($checked)->toBeGreaterThan(80);
});

test('signing in takes the field professional to the field app, whose page carries no company data', function () {
    $this->actingAs($this->worker)->get('/dashboard')->assertRedirect(route('field.show'));
    $this->actingAs($this->worker)->get('/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertStatus(409)->assertHeader('X-Inertia-Location', route('field.show'));

    fieldAppointment($this);
    $this->actingAs($this->worker)->get('/campo')->assertOk()->assertDontSee('Maria')->assertDontSee($this->worker->email)->assertDontSee($this->tenant->name);
    auth()->logout();
    $this->get('/campo')->assertRedirect('/login');
    $this->getJson('/campo/dados')->assertUnauthorized();
});

test('the day brings only the own appointments of today and tomorrow, and earlier ones left open', function () {
    $today = fieldAppointment($this);
    $tomorrow = fieldAppointment($this, '2026-12-23 23:30');
    fieldAppointment($this, '2026-12-24 08:00');
    fieldAppointment($this, '2026-12-21 08:00');
    $open = fieldAppointment($this, '2026-12-21 14:00');
    sendCheck($this, $open, 'check_in')->assertCreated();

    $colleague = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    fieldAppointment($this, attributes: ['professional_id' => $colleague->id]);

    $this->actingAs($this->worker)->getJson('/campo/dados')
        ->assertOk()
        ->assertJsonPath('today', '2026-12-22')
        ->assertJsonPath('appointments.*.id', [$open->id, $today->id, $tomorrow->id])
        ->assertJsonPath('appointments.1.time', '11:00')
        ->assertJsonPath('appointments.1.address', 'Rua A, 10, Santos - SP')
        ->assertJsonPath('appointments.0.check_in.at', '10:00');
});

test('check-in starts the service and check-out concludes it, with the time and the place', function () {
    $appointment = fieldAppointment($this);

    sendCheck($this, $appointment, 'check_in', ['latitude' => -23.9608, 'longitude' => -46.3336, 'accuracy_meters' => 12])->assertCreated()->assertJsonPath('conflict', null);
    expect($appointment->serviceRequest->fresh()->status)->toBe(RequestStatus::InProgress);

    $this->travel(50)->minutes();
    sendCheck($this, $appointment, 'check_out', ['outcome' => 'completed'])->assertCreated();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Completed)
        ->and($appointment->serviceRequest->fresh()->status)->toBe(RequestStatus::Completed);

    $this->actingAs($this->owner)->get("/solicitacoes/{$appointment->service_request_id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('appointments.0.field_checks', 2)
        ->where('appointments.0.field_checks.0.at', '22/12/2026 10:00')
        ->where('appointments.0.field_checks.0.map_url', 'https://www.google.com/maps/search/?api=1&query=-23.960800,-46.333600')
        ->where('appointments.0.field_checks.1.at', '22/12/2026 10:50'));
});

test('a record made offline keeps the time of the tap, even with the clock of the phone wrong', function () {
    $appointment = fieldAppointment($this);

    // The phone is a day ahead; between the tap and the sending there were three hours.
    sendCheck($this, $appointment, 'check_in', [
        'occurred_at' => now()->addDay()->subHours(3)->toIso8601String(),
        'sent_at' => now()->addDay()->toIso8601String(),
    ])->assertCreated();

    expect(FieldCheck::query()->sole()->occurred_at->equalTo(now()->subHours(3)))->toBeTrue();
});

test('sending the same record again changes nothing', function () {
    $appointment = fieldAppointment($this);
    $uuid = (string) Str::uuid();

    sendCheck($this, $appointment, 'check_in', ['client_uuid' => $uuid])->assertCreated();
    sendCheck($this, $appointment, 'check_in', ['client_uuid' => $uuid])->assertOk();
    sendCheck($this, $appointment, 'check_in')->assertOk();

    expect(FieldCheck::query()->count())->toBe(1)
        ->and($appointment->serviceRequest->events()->where('type', 'field_check')->count())->toBe(1);
});

test('a record of an appointment cancelled meanwhile is kept, with the reason, and does not move the request', function () {
    $appointment = fieldAppointment($this);
    app(AppointmentScheduler::class)->cancel($appointment, 'Cliente desistiu', $this->owner);

    sendCheck($this, $appointment, 'check_in')->assertCreated()->assertJsonPath('conflict', fn (?string $conflict): bool => str_contains((string) $conflict, 'Cancelado'));
    sendCheck($this, $appointment, 'check_out', ['outcome' => 'completed'])->assertCreated();

    expect(FieldCheck::query()->whereNotNull('conflict')->count())->toBe(2)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and($appointment->serviceRequest->fresh()->status)->toBe(RequestStatus::Triaged);
});

test('the check-out needs the check-in, an outcome, and a note when the service was not concluded', function () {
    $appointment = fieldAppointment($this);

    sendCheck($this, $appointment, 'check_out', ['outcome' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('type');
    sendCheck($this, $appointment, 'check_in')->assertCreated();
    sendCheck($this, $appointment, 'check_out')->assertJsonValidationErrors('outcome');
    sendCheck($this, $appointment, 'check_out', ['outcome' => 'pending'])->assertJsonValidationErrors('note');
    sendCheck($this, $appointment, 'check_out', ['outcome' => 'pending', 'note' => 'Falta uma peça'])->assertCreated();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Scheduled)
        ->and($appointment->serviceRequest->fresh()->status)->toBe(RequestStatus::InProgress);
});

test('a service not performed closes the request with the reason', function () {
    $appointment = fieldAppointment($this);
    sendCheck($this, $appointment, 'check_in')->assertCreated();
    sendCheck($this, $appointment, 'check_out', ['outcome' => 'not_performed', 'note' => 'Cliente ausente'])->assertCreated();

    expect($appointment->serviceRequest->fresh())->status->toBe(RequestStatus::NotPerformed)->closing_reason->toBe('Cliente ausente');
});

test('a technical visit returns to triage with what was seen, up to the longest note', function () {
    $visit = fieldAppointment($this, attributes: ['kind' => AppointmentKind::Evaluation]);
    $findings = str_repeat('a', 450);

    sendCheck($this, $visit, 'check_in')->assertCreated()->assertJsonPath('conflict', null);
    expect($visit->serviceRequest->fresh()->status)->toBe(RequestStatus::Scheduled);

    sendCheck($this, $visit, 'check_out', ['outcome' => 'completed'])->assertJsonValidationErrors('note');
    sendCheck($this, $visit, 'check_out', ['outcome' => 'not_performed', 'note' => 'x'])->assertJsonValidationErrors('outcome');
    sendCheck($this, $visit, 'check_out', ['outcome' => 'completed', 'note' => $findings])->assertCreated()->assertJsonPath('conflict', null);

    expect($visit->fresh())->visit_findings->toBe($findings)->status->toBe(AppointmentStatus::Completed)
        ->and($visit->serviceRequest->fresh()->status)->toBe(RequestStatus::Triaged);
});

test('nobody records on the appointment of a colleague or of another company', function () {
    $colleague = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $theirs = fieldAppointment($this, attributes: ['professional_id' => $colleague->id]);
    sendCheck($this, $theirs, 'check_in')->assertNotFound();

    $other = Tenant::factory()->create();
    $stranger = User::factory()->create();
    TenantUser::factory()->create(['tenant_id' => $other->id, 'user_id' => $stranger->id, 'role' => TenantRole::Field]);
    $professional = Professional::factory()->create(['tenant_id' => $other->id]);
    $professional->forceFill(['user_id' => $stranger->id])->save();
    sendCheck($this, fieldAppointment($this), 'check_in', as: $stranger)->assertNotFound();

    // Without a professional, the owner sees an empty day and records nothing.
    $this->actingAs($this->owner)->getJson('/campo/dados')->assertOk()->assertJsonPath('professional', null)->assertJsonPath('appointments', []);
    sendCheck($this, fieldAppointment($this), 'check_in', as: $this->owner)->assertForbidden();
});

test('the owner creates the login of a professional, takes it away, and links someone who already uses the panel', function () {
    $professional = Professional::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'João']);
    $access = "/profissionais/{$professional->id}/acesso";
    $login = ['access_email' => 'Joao@Example.test', 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026'];

    $this->actingAs($this->owner)->post($access, $login)->assertSessionHasNoErrors()->assertRedirect("/profissionais/{$professional->id}/editar");
    $membership = TenantUser::query()->where('user_id', $professional->fresh()->user_id)->sole();
    expect($membership->role)->toBe(TenantRole::Field)->and($membership->user->email)->toBe('joao@example.test');

    $this->actingAs($this->owner)->post($access, [...$login, 'access_email' => 'outro@example.test'])->assertSessionHasErrors('user_id');

    $this->actingAs($this->owner)->delete($access)->assertSessionHasNoErrors();
    expect($professional->fresh()->user_id)->toBeNull()->and($membership->fresh()->status)->toBe(MembershipStatus::Inactive);

    $this->actingAs($this->owner)->post($access, ['user_id' => $this->worker->id])->assertSessionHasErrors('user_id');
    $this->actingAs($this->owner)->post($access, ['user_id' => User::factory()->create()->id])->assertSessionHasErrors('user_id');
    $this->actingAs($this->owner)->post($access, ['user_id' => $this->owner->id])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('fieldApp', true));
    $this->actingAs($this->owner)->delete($access);
    expect(TenantUser::query()->where('user_id', $this->owner->id)->sole()->status)->toBe(MembershipStatus::Active);
});

test('an operator does not manage the access and an admin does', function () {
    $professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);
    $operator = User::factory()->create();
    TenantUser::factory()->create(['tenant_id' => $this->tenant->id, 'user_id' => $operator->id]);
    $admin = User::factory()->create();
    TenantUser::factory()->admin()->create(['tenant_id' => $this->tenant->id, 'user_id' => $admin->id]);

    $this->actingAs($operator)->post("/profissionais/{$professional->id}/acesso", ['user_id' => $operator->id])->assertForbidden();
    $this->actingAs($admin)->post("/profissionais/{$professional->id}/acesso", ['user_id' => $operator->id])->assertSessionHasNoErrors();
});

test('the login of a professional takes a seat of the plan', function () {
    $plan = Plan::query()->whereNotNull('included_users')->first();
    $plan->forceFill(['included_users' => 2])->save();
    (new Subscription)->forceFill(['tenant_id' => $this->tenant->id, 'plan_id' => $plan->id, 'status' => 'trialing', 'trial_ends_at' => now()->addDays(7)])->save();
    $professional = Professional::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->actingAs($this->owner)->post("/profissionais/{$professional->id}/acesso", ['access_email' => 'novo@example.test', 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026'])
        ->assertSessionHasErrors('seats');

    expect($professional->fresh()->user_id)->toBeNull()->and(User::query()->where('email', 'novo@example.test')->exists())->toBeFalse();
});

test('field professionals get no notice of the company and are not assigned to requests', function () {
    $appointment = fieldAppointment($this);
    app(OperationalNotifier::class)->requestReceived($appointment->serviceRequest, null);

    expect(TenantNotification::query()->pluck('user_id')->all())->toBe([$this->owner->id]);

    $this->actingAs($this->owner)->patch("/solicitacoes/{$appointment->service_request_id}/responsavel", ['assigned_user_id' => $this->worker->id])->assertSessionHasErrors('assigned_user_id');
});

test('the manifest and the worker are public, and the worker lists the files to keep', function () {
    $this->get('/campo/manifesto')->assertOk()->assertHeader('Content-Type', 'application/manifest+json')->assertJsonPath('scope', '/campo');

    foreach (['192', '512'] as $size) {
        expect(getimagesize(public_path("images/campo-{$size}.png"))[0])->toBe((int) $size);
    }

    $public = storage_path('framework/testing/campo-'.Str::random(8));
    File::ensureDirectoryExists($public.'/build');
    $this->app->usePublicPath($public);

    try {
        $this->get('/campo/sw')->assertNotFound();

        File::put($public.'/build/manifest.json', (string) json_encode([
            'resources/js/field/main.tsx' => ['file' => 'assets/main-1.js', 'imports' => ['_shared.js']],
            'resources/js/field/worker.ts' => ['file' => 'assets/worker-1.js', 'imports' => ['_shared.js']],
            'resources/css/app.css' => ['file' => 'assets/app-1.css'],
            '_shared.js' => ['file' => 'assets/shared-1.js'],
        ]));

        $this->get('/campo/sw')
            ->assertOk()
            ->assertHeader('Service-Worker-Allowed', '/campo')
            ->assertSee('import "/build/assets/worker-1.js";', false)
            ->assertSee('"files":["/build/assets/main-1.js","/build/assets/app-1.css","/build/assets/shared-1.js"]', false);
    } finally {
        File::deleteDirectory($public);
    }
});
