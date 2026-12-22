<?php

use App\Enums\BillingSource;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Quote;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantNotification;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\OperationalMail;
use App\Services\Billing\SubscriptionService;
use App\Services\Tenancy\CancelledCompanyErasure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

/**
 * Data of cancelled companies: owners warned 15 days before, everything but the billing history erased 90 days after
 * the cancellation.
 */
beforeEach(function () {
    $this->freezeSecond();
    enableBillingEnforcement();
    config(['platform.company_erasure' => ['enabled' => true, 'days' => 90, 'notice_days' => 15]]);
    Notification::fake();
    Storage::fake('local');

    $this->gone = companyWithData('Clima Encerrado', '11222333000181');
    $this->other = companyWithData('Clima Ativo', '99888777000166');
    $this->owner = User::query()->where('email', 'clima-encerrado@example.test')->sole();
});

function companyWithData(string $name, string $document): Tenant
{
    $slug = str($name)->slug()->value();
    $tenant = Tenant::factory()->create(['name' => $name, 'document' => $document, 'email' => "contato-{$slug}@example.test", 'phone' => '11999990000']);
    $owner = User::factory()->create(['email' => "{$slug}@example.test"]);
    TenantUser::factory()->owner()->create(['tenant_id' => $tenant->id, 'user_id' => $owner->id]);

    $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);
    $service = Service::factory()->create(['tenant_id' => $tenant->id]);
    $professional = Professional::factory()->create(['tenant_id' => $tenant->id]);
    $request = ServiceRequest::factory()->create(['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'service_id' => $service->id]);
    $appointment = Appointment::factory()->create(['tenant_id' => $tenant->id, 'service_request_id' => $request->id, 'professional_id' => $professional->id]);
    DB::table('service_request_events')->insert(['tenant_id' => $tenant->id, 'service_request_id' => $request->id, 'type' => 'created']);
    Quote::factory()->create(['tenant_id' => $tenant->id, 'service_request_id' => $request->id]);
    DB::table('support_tickets')->insert(['tenant_id' => $tenant->id, 'opened_by' => $owner->id, 'subject' => 'Dúvida', 'description' => 'Telefone do cliente', 'category' => 'other', 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('field_checks')->insert(['tenant_id' => $tenant->id, 'appointment_id' => $appointment->id, 'professional_id' => $professional->id, 'user_id' => $owner->id, 'client_uuid' => fake()->uuid(), 'type' => 'check_in', 'occurred_at' => now(), 'latitude' => -23.5, 'longitude' => -46.6]);

    $website = DB::table('tenant_websites')->insertGetId(['tenant_id' => $tenant->id, 'name' => $name, 'draft_content' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $version = DB::table('website_versions')->insertGetId(['tenant_id' => $tenant->id, 'tenant_website_id' => $website, 'version' => 1, 'content' => '{}', 'published_at' => now()]);
    DB::table('tenant_websites')->where('id', $website)->update(['published_version_id' => $version]);

    AuditLog::query()->create(['tenant_id' => $tenant->id, 'action' => 'customer.created', 'metadata' => ['name' => 'Maria']]);
    AuditLog::query()->create(['tenant_id' => $tenant->id, 'action' => 'subscription.plan_changed', 'metadata' => []]);
    DB::table('sessions')->insert(['id' => 'sessao-'.$tenant->id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    DB::table('password_reset_tokens')->insert(['email' => $owner->email, 'token' => 'x']);
    Storage::disk('local')->put("websites/{$tenant->id}/logo.webp", 'imagem');

    app(SubscriptionService::class)->startTrial($tenant, BillingSource::System);

    return $tenant;
}

function cancelCompany(Tenant $tenant): Subscription
{
    return app(SubscriptionService::class)->cancelNow(Subscription::query()->forTenant($tenant)->firstOrFail(), User::factory()->rootAdmin()->create(), 'Pedido da empresa');
}

/**
 * @return array<string, int>
 */
function rowsPerTable(Tenant $tenant): array
{
    return collect(CancelledCompanyErasure::ERASED_TABLES)
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->where('tenant_id', $tenant->id)->count()])
        ->all();
}

function warnThenWait(object $test): void
{
    $test->travel(75)->days();
    $test->artisan('companies:erase-cancelled', ['--execute' => true])->assertSuccessful();
    $test->travel(15)->days();
    $test->travel(1)->minutes();
}

test('every table with company data is either erased or kept on purpose', function () {
    expect(app(CancelledCompanyErasure::class)->unclassifiedTables())->toBe([])
        ->and(array_intersect(CancelledCompanyErasure::ERASED_TABLES, CancelledCompanyErasure::RETAINED_TABLES))->toBe([]);
});

test('the owners are warned once, 15 days before, and nothing is erased yet', function () {
    cancelCompany($this->gone);

    $this->travel(74)->days();
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->assertSuccessful();
    expect($this->gone->fresh()->erasure_notified_at)->toBeNull();

    $this->travel(1)->days();
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->assertSuccessful();
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->assertSuccessful();

    $notices = TenantNotification::query()->where('tenant_id', $this->gone->id)->where('title', 'Os dados da sua empresa serão apagados')->get();

    expect($notices)->toHaveCount(1)
        ->and($notices->first()->body)->toContain(now()->addDays(15)->setTimezone($this->gone->timezone)->format('d/m/Y'))
        ->and(Customer::query()->where('tenant_id', $this->gone->id)->count())->toBe(1)
        ->and(TenantNotification::query()->where('tenant_id', $this->other->id)->count())->toBe(0);

    Notification::assertSentTo($this->owner, OperationalMail::class);
});

test('after 90 days everything but the billing history is erased, and other companies are untouched', function () {
    cancelCompany($this->gone);
    $before = rowsPerTable($this->other);
    warnThenWait($this);

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('1 apagada(s), 0 falha(s)')->assertSuccessful();

    $gone = $this->gone->fresh();

    expect(array_sum(rowsPerTable($gone)))->toBe(0)
        ->and(rowsPerTable($this->other))->toBe($before)
        ->and(User::query()->whereKey($this->owner->id)->exists())->toBeFalse()
        ->and(User::query()->where('email', 'clima-ativo@example.test')->exists())->toBeTrue()
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['sessao-'.$this->other->id])
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['clima-ativo@example.test'])
        ->and($gone->name)->toBe('Clima Encerrado')
        ->and($gone->status)->toBe(TenantStatus::Cancelled)
        ->and([$gone->document, $gone->email, $gone->phone])->toBe([null, null, null])
        ->and($gone->retained_document)->toBe('11222333000181')
        ->and($gone->data_erased_at)->not->toBeNull()
        ->and(Subscription::query()->forTenant($gone)->count())->toBe(1)
        ->and(DB::table('subscription_events')->where('tenant_id', $gone->id)->count())->toBeGreaterThan(0)
        ->and(AuditLog::query()->where('tenant_id', $gone->id)->pluck('action')->sort()->values()->all())->toBe(['platform.company_erased', 'subscription.cancelled', 'subscription.plan_changed']);

    Storage::disk('local')->assertMissing("websites/{$gone->id}/logo.webp");
    Storage::disk('local')->assertExists("websites/{$this->other->id}/logo.webp");

    // A second run finds nothing left to do, and the same company may register again with its document.
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('0 apagada(s)')->assertSuccessful();
    expect(Tenant::factory()->create(['document' => '11222333000181'])->exists)->toBeTrue();

    $this->actingAs(User::factory()->rootAdmin()->create())->get("/rootadmin/tenants/{$gone->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('tenant.document', '11222333000181')->whereNot('tenant.data_erased_at', null));
});

test('a user of another company and a platform administrator are kept', function () {
    TenantUser::factory()->admin()->create(['tenant_id' => $this->other->id, 'user_id' => $this->owner->id]);
    $root = User::factory()->rootAdmin()->create();
    TenantUser::factory()->admin()->create(['tenant_id' => $this->gone->id, 'user_id' => $root->id]);

    cancelCompany($this->gone);
    warnThenWait($this);
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->assertSuccessful();

    expect($this->gone->fresh()->data_erased_at)->not->toBeNull()
        ->and(User::query()->whereKey([$this->owner->id, $root->id])->count())->toBe(2)
        ->and(TenantUser::query()->where('user_id', $this->owner->id)->pluck('tenant_id')->all())->toBe([$this->other->id]);
});

test('a company that contracted again is not erased, even when it was already selected', function () {
    $subscription = cancelCompany($this->gone);
    warnThenWait($this);
    $selected = app(CancelledCompanyErasure::class)->toErase()->sole();

    $subscription->fresh()->forceFill(['status' => SubscriptionStatus::Active, 'cancelled_at' => null])->save();

    expect(app(CancelledCompanyErasure::class)->erase($selected))->toBeNull()
        ->and(Customer::query()->where('tenant_id', $this->gone->id)->count())->toBe(1);
});

test('a charge still open for payment holds the erasure', function () {
    $subscription = cancelCompany($this->gone);
    warnThenWait($this);
    $charge = DB::table('billing_charges')->insertGetId([
        'tenant_id' => $this->gone->id, 'subscription_id' => $subscription->id, 'plan_id' => $subscription->plan_id, 'period_start' => now(), 'period_end' => now()->addMonth(),
        'billing_interval' => 'monthly', 'amount_cents' => 13990, 'due_date' => now()->addDays(3)->toDateString(), 'status' => 'waiting', 'method' => 'pix', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('0 apagada(s)')->assertSuccessful();
    DB::table('billing_charges')->where('id', $charge)->update(['status' => 'cancelled']);
    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('1 apagada(s)')->assertSuccessful();

    expect(DB::table('billing_charges')->where('id', $charge)->exists())->toBeTrue();
});

test('a company cancelled long before still gets the full notice, and an old warning does not count for a new cancellation', function () {
    $subscription = cancelCompany($this->gone);
    $this->travel(200)->days();

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('1 empresa(s) avisada(s), 0 apagada(s)')->assertSuccessful();

    $this->travel(20)->days();
    $subscription->fresh()->forceFill(['cancelled_at' => now()])->save();
    $this->travel(91)->days();

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('1 empresa(s) avisada(s), 0 apagada(s)')->assertSuccessful();
    expect(Customer::query()->where('tenant_id', $this->gone->id)->count())->toBe(1);
});

test('without --execute it only reports', function () {
    cancelCompany($this->gone);
    $this->travel(75)->days();

    $this->artisan('companies:erase-cancelled')->expectsOutputToContain('1 empresa(s) a avisar e 0 a apagar. Nada foi alterado.')->assertSuccessful();

    expect($this->gone->fresh()->erasure_notified_at)->toBeNull();
});

test('it is refused while turned off or while billing is not in force', function (array $config) {
    cancelCompany($this->gone);
    warnThenWait($this);
    config($config);

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->assertFailed();

    expect(Customer::query()->where('tenant_id', $this->gone->id)->count())->toBe(1);
})->with([
    'turned off' => [['platform.company_erasure.enabled' => false]],
    'billing not in force' => [['platform.billing_enforcement_enabled' => false]],
]);

test('a new table without a rule stops the routine', function () {
    $service = Mockery::mock(CancelledCompanyErasure::class)->makePartial();
    $service->shouldReceive('inForce')->andReturnTrue();
    $service->shouldReceive('unclassifiedTables')->andReturn(['tabela_nova']);
    app()->instance(CancelledCompanyErasure::class, $service);

    $this->artisan('companies:erase-cancelled', ['--execute' => true])->expectsOutputToContain('tabela_nova')->assertFailed();
});

test('the owner of a cancelled company sees the date of the erasure', function () {
    cancelCompany($this->gone);

    $this->actingAs($this->owner)->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('subscription.data_erased_on', now()->addDays(90)->setTimezone($this->gone->timezone)->format('d/m/Y')));

    config(['platform.company_erasure.enabled' => false]);
    $this->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page->where('subscription.data_erased_on', null));
});

test('by default it is scheduled daily and only reports', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'companies:erase-cancelled'));

    expect($event->expression)->toBe('0 7 * * *')->and((string) $event->command)->not->toContain('--execute');
});
