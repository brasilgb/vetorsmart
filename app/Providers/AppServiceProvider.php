<?php

namespace App\Providers;

use App\Models\User;
use App\Notifications\OperationalMail;
use App\Services\Assistant\AssistantProvider;
use App\Services\Assistant\Providers\NullAssistantProvider;
use App\Services\Tenancy\TenantContext;
use App\Services\Websites\DnsDomainVerifier;
use App\Services\Websites\DomainVerifier;
use App\Support\DatabaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped so each request and each queued job starts without a previous tenant.
        $this->app->scoped(TenantContext::class);
        $this->app->bind(DomainVerifier::class, DnsDomainVerifier::class);

        // No language-model provider is bundled or assumed. The deterministic flow runs with the null provider.
        $this->app->bind(AssistantProvider::class, NullAssistantProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureGates();
        $this->configureTrustedProxies();
        $this->configureRateLimiters();
        $this->guardDatabaseSafety();
        $this->trackOperationalMail();
    }

    /**
     * An operational e-mail accepted by the mail server counts as sent on its notice (notification_deliveries). Only the
     * mail channel reports this, after a real send: nothing is marked as delivered in advance.
     */
    protected function trackOperationalMail(): void
    {
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->notification instanceof OperationalMail && $event->notification->deliveryKey !== null) {
                DB::table('notification_deliveries')->where('dedupe_key', $event->notification->deliveryKey)->increment('mail_sent', 1, ['updated_at' => now()]);
            }
        });
    }

    /**
     * Automated tests and destructive console commands may only touch a database that passes App\Support\DatabaseGuard:
     * local host, a name ending in _test, and an explicit confirmation of that same name in configuration.
     */
    protected function guardDatabaseSafety(): void
    {
        $connection = (string) config('database.default');
        $settings = (array) config("database.connections.{$connection}", []);
        $environment = $this->app->environment();
        $database = isset($settings['database']) ? (string) $settings['database'] : null;

        $refusal = DatabaseGuard::refusal(
            environment: $environment,
            runningTests: $this->app->runningUnitTests(),
            driver: (string) ($settings['driver'] ?? ''),
            host: isset($settings['host']) ? (string) $settings['host'] : null,
            database: $database,
            explicitTestDatabase: config('platform.test_database'),
            explicitDestructiveDatabase: config('platform.destructive_database'),
        );

        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($environment, $settings, $database): void {
            $refusal = DatabaseGuard::refusal(
                environment: $environment,
                runningTests: false,
                driver: (string) ($settings['driver'] ?? ''),
                host: isset($settings['host']) ? (string) $settings['host'] : null,
                database: $database,
                explicitTestDatabase: null,
                explicitDestructiveDatabase: config('platform.destructive_database'),
                command: $event->command,
            );

            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }
        });
    }

    /**
     * Public visitor routes: limited per client and per company site (/{segment}/{company} on the main domain, or the
     * company's own hostname), so one visitor cannot flood a company's chat and companies never share a limit.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('assistant-public', fn (Request $request): array => [
            Limit::perMinute((int) config('assistant.public_requests_per_minute', 30))->by($request->ip().'|'.$this->siteKey($request)),
            // All visitors of one site together: a distributed burst cannot flood a company's chat.
            Limit::perMinute((int) config('assistant.site_requests_per_minute', 600))->by('assistant-site:'.$this->siteKey($request)),
        ]);

        // Confirmation links: enough to try again, never enough to flood an inbox.
        RateLimiter::for('email-confirmation', fn (Request $request): array => [
            Limit::perMinute(2)->by('email-confirmation:'.$request->user()?->getAuthIdentifier()),
            Limit::perHour(6)->by('email-confirmation-hour:'.$request->user()?->getAuthIdentifier()),
        ]);

        // New conversations of one site, across every visitor: each one is a stored record of the company.
        RateLimiter::for('assistant-start', fn (Request $request): Limit => Limit::perHour((int) config('assistant.site_conversations_per_hour', 120))->by('assistant-start:'.$this->siteKey($request)));

        // Regional Portal search: generous for people, short enough to make scraping the directory slow.
        RateLimiter::for('portal-search', fn (Request $request): Limit => Limit::perMinute(60)->by('portal:'.$request->ip()));

        // Municipality lookups of the portal and the sites: suggestions while typing, and "Usar minha localização".
        RateLimiter::for('location-suggest', fn (Request $request): Limit => Limit::perMinute(90)->by('location-suggest:'.$request->ip()));
        RateLimiter::for('location-locate', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('geolocation.visitor_per_minute', 6)))->by('location-locate:'.$request->ip()));

        // Free times of the request form: a visitor browsing days, never a crawler walking the calendar.
        RateLimiter::for('site-slots', fn (Request $request): array => [
            Limit::perMinute(30)->by('site-slots:'.$request->ip().'|'.$this->siteKey($request)),
            Limit::perHour(200)->by('site-slots-hour:'.$request->ip().'|'.$this->siteKey($request)),
        ]);

        // Contact form of the landing page: enough to correct a mistake, never enough to flood the CRM.
        RateLimiter::for('sales-contact', fn (Request $request): array => [
            Limit::perMinute(5)->by('sales-contact:'.$request->ip()),
            Limit::perHour(20)->by('sales-contact-hour:'.$request->ip()),
        ]);

        // Request form of a public site: a few sends per visitor and company, and a ceiling per company across every
        // visitor, so the triage queue cannot be flooded from many addresses.
        RateLimiter::for('site-request', fn (Request $request): array => [
            Limit::perMinute(3)->by('site-request:'.$request->ip().'|'.$this->siteKey($request)),
            Limit::perHour(10)->by('site-request-hour:'.$request->ip().'|'.$this->siteKey($request)),
            Limit::perHour((int) config('platform.site_requests_per_hour', 60))->by('site-request-site:'.$this->siteKey($request)),
        ]);
    }

    /**
     * The public site a request belongs to: /{segment}/{company} on the main domain, or the company's own hostname.
     */
    private function siteKey(Request $request): string
    {
        return is_string($request->route('segment')) ? $request->route('segment').'/'.$request->route('company') : $request->getHost();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // The product is Portuguese (Brazil). Strings missing in lang/pt_BR fall back to English.
        app()->setLocale('pt_BR');

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Simple policy for every account: at least 8 characters of any kind (digits only is accepted),
        // no upper bound below the framework limits. See App\Services\PasswordPolicy.
        Password::defaults(fn (): Password => Password::min(8));
    }

    /**
     * Configure global authorization gates.
     */
    protected function configureGates(): void
    {
        // Platform authority, separate from tenant roles. It never grants access to tenant data.
        Gate::define('platform-admin', fn (User $user): bool => $user->isRootAdmin());
    }

    /**
     * Forwarded headers are trusted only from the proxies listed in configuration.
     */
    protected function configureTrustedProxies(): void
    {
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) config('platform.trusted_proxies')))));

        if ($proxies === []) {
            return;
        }

        Request::setTrustedProxies($proxies, Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
    }
}
