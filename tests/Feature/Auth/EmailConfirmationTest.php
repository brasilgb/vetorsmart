<?php

use App\Enums\BillingSource;
use App\Models\Appointment;
use App\Models\BillingCharge;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\EmailConfirmationNotification;
use App\Notifications\OperationalMail;
use App\Notifications\WelcomeNotification;
use App\Services\Billing\SubscriptionService;
use App\Services\EmailOwnership;
use App\Services\OperationalNotifier;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/**
 * Registration is open; e-mails to customers and contracting wait for the confirmed address of an owner.
 */
beforeEach(function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.com']);
    Notification::fake();

    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->unverified()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);
    $this->ownership = app(EmailOwnership::class);
});

function appointmentDueForReminder(Tenant $tenant): Appointment
{
    $request = ServiceRequest::factory()->create([
        'tenant_id' => $tenant->id,
        'customer_id' => Customer::factory()->create(['tenant_id' => $tenant->id, 'email' => 'cliente@example.test'])->id,
        'service_id' => Service::factory()->create(['tenant_id' => $tenant->id])->id,
    ]);

    return tap(Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'service_request_id' => $request->id,
        'professional_id' => Professional::factory()->create(['tenant_id' => $tenant->id])->id,
        'starts_at' => now()->addHours(20),
        'ends_at' => now()->addHours(21),
    ]), fn (Appointment $appointment) => Appointment::query()->whereKey($appointment->id)->toBase()->update(['updated_at' => now()->subDay()]));
}

function mailsToCustomers(): int
{
    $count = 0;
    Notification::assertSentOnDemand(OperationalMail::class, function () use (&$count): bool {
        $count++;

        return true;
    });

    return $count;
}

test('a company with no confirmed owner sends nothing to customers, and the reminder goes out once it is confirmed', function () {
    $appointment = appointmentDueForReminder($this->tenant);

    app(OperationalNotifier::class)->requestReceived($appointment->serviceRequest, null);
    $this->artisan('appointments:remind')->assertSuccessful();

    Notification::assertNotSentTo(Notification::route('mail', 'cliente@example.test'), OperationalMail::class);
    Notification::assertSentTo($this->owner, OperationalMail::class);
    expect($appointment->fresh()->reminder_sent_at)->toBeNull();

    $this->owner->markEmailAsVerified();
    $this->artisan('appointments:remind')->assertSuccessful();

    expect($appointment->fresh()->reminder_sent_at)->not->toBeNull()->and(mailsToCustomers())->toBe(1);
});

test('accounts from before the rule keep sending to customers', function () {
    $migration = require database_path('migrations/2026_12_22_170000_keep_customer_emails_of_existing_accounts.php');
    $migration->up();

    expect($this->owner->fresh()->email_verified_at)->toBeNull()
        ->and($this->owner->fresh()->email_verification_legacy_at)->not->toBeNull();

    appointmentDueForReminder($this->tenant);
    $this->artisan('appointments:remind')->assertSuccessful();

    expect(mailsToCustomers())->toBe(1);
});

test('only an active owner counts, not another member', function () {
    TenantUser::factory()->admin()->create(['tenant_id' => $this->tenant->id, 'user_id' => User::factory()->create()->id]);
    expect($this->ownership->mayWriteToCustomers($this->tenant))->toBeFalse();

    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => User::factory()->create()->id]);
    expect($this->ownership->mayWriteToCustomers($this->tenant))->toBeTrue();
});

test('without SMTP nothing is required', function () {
    config(['mail.default' => 'log']);

    expect($this->ownership->mayWriteToCustomers($this->tenant))->toBeTrue();
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('emailConfirmation', null));
    $this->post(route('email-confirmation.send'));
    Notification::assertNothingSent();
});

test('the panel stays open and tells the owner and the team', function () {
    $this->actingAs($this->owner)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('emailConfirmation', ['email' => $this->owner->email, 'paused' => true]));

    $admin = User::factory()->create();
    TenantUser::factory()->admin()->create(['tenant_id' => $this->tenant->id, 'user_id' => $admin->id]);
    $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('emailConfirmation', ['email' => null, 'paused' => true]));

    $this->owner->forceFill(['email_verification_legacy_at' => now()])->save();
    $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('emailConfirmation', null));
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('emailConfirmation.paused', false));

    $this->owner->markEmailAsVerified();
    $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('emailConfirmation', null));
});

test('the link is sent on request, a few times at most, and confirms the address', function () {
    $this->actingAs($this->owner);
    $this->post(route('email-confirmation.send'))->assertRedirect();
    $this->post(route('email-confirmation.send'))->assertRedirect();
    $this->post(route('email-confirmation.send'))->assertTooManyRequests();
    Notification::assertSentToTimes($this->owner, EmailConfirmationNotification::class, 2);

    $this->get(confirmationPath($this->owner))->assertRedirect(route('dashboard'));

    expect($this->owner->fresh()->hasVerifiedEmail())->toBeTrue();
});

function confirmationPath(User $user): string
{
    return str(EmailConfirmationNotification::link($user))->after(config('platform.public_url'))->value();
}

test('a link confirms only for its signed-in account, address and validity', function () {
    $link = confirmationPath($this->owner);

    // Not signed in, as a mail scanner would be: asks for the login and confirms nothing.
    $this->get($link)->assertRedirect(route('login'));

    $this->actingAs(User::factory()->unverified()->create())->get($link)->assertRedirect(route('dashboard'));
    $this->actingAs($this->owner)->get($link.'0')->assertRedirect(route('dashboard'));
    $this->travel(25)->hours();
    $this->get($link)->assertRedirect(route('dashboard'));
    expect(User::query()->whereNotNull('email_verified_at')->count())->toBe(0);

    $fresh = confirmationPath($this->owner);
    $this->owner->forceFill(['email' => 'outro@example.test'])->save();
    $this->get($fresh)->assertRedirect(route('dashboard'));
    expect($this->owner->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('a new address has to be confirmed again and the link is sent to it', function () {
    $this->owner->forceFill(['email_verified_at' => now(), 'email_verification_legacy_at' => now()])->save();

    $this->actingAs($this->owner)->patch(route('profile.update'), ['name' => 'Ana', 'email' => 'nova@example.test'])->assertSessionHasNoErrors();

    $owner = $this->owner->fresh();
    expect($owner->email_verified_at)->toBeNull()->and($owner->email_verification_legacy_at)->toBeNull();
    Notification::assertSentTo($owner, EmailConfirmationNotification::class);
});

test('contracting waits for the confirmation, even for older accounts, but a company that already paid can renew', function () {
    enableBillingEnforcement();
    $this->owner->forceFill(['email_verification_legacy_at' => now()])->save();
    $subscription = app(SubscriptionService::class)->startTrial($this->tenant, BillingSource::System);

    $this->actingAs($this->owner)->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page->where('mustConfirmEmail', true));
    $this->post('/assinatura/contratar', ['method' => 'pix', 'interval' => 'monthly'])->assertSessionHasErrors('email');
    expect(BillingCharge::query()->count())->toBe(0);

    Subscription::query()->whereKey($subscription->id)->toBase()->update(['current_period_end' => now()->addDays(3)]);
    $this->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page->where('mustConfirmEmail', false));
    $this->post('/assinatura/contratar', ['method' => 'pix', 'interval' => 'monthly'])->assertSessionDoesntHaveErrors('email');

    Subscription::query()->whereKey($subscription->id)->toBase()->update(['current_period_end' => null]);
    $this->owner->markEmailAsVerified();
    $this->get('/assinatura')->assertInertia(fn (AssertableInertia $page) => $page->where('mustConfirmEmail', false));
});

test('the welcome message of a new owner carries the confirmation link, and the one of a team member does not', function () {
    expect((new WelcomeNotification('Empresa'))->toMail($this->owner)->actionUrl)->toContain('/settings/email/confirmar/')
        ->and((new WelcomeNotification('Empresa', addedByTeam: true))->toMail($this->owner)->actionUrl)->toBe(route('login'));
});
