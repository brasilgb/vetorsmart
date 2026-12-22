<?php

use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureSubscriptionAllowsAccess;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SiteHostGuard;
use App\Services\Websites\TrustedHosts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the central host, base-domain subdomains and verified custom domains are accepted.
        // Any other Host header is rejected before it reaches routing or the database.
        $middleware->trustHosts(at: fn (): array => app(TrustedHosts::class)->patterns());

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // "Usar minha localização" only answers which municipality a position is in: no session, no record, no company.
        $middleware->validateCsrfTokens(except: ['localizacao/municipio']);

        // Every response, including errors and the API.
        $middleware->append(SecurityHeaders::class);
        $middleware->append(ContentSecurityPolicy::class);

        $middleware->web(prepend: [
            SiteHostGuard::class,
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            EnsureAccountIsActive::class,
        ]);

        $middleware->alias([
            'tenant.resolve' => ResolveTenant::class,
            'subscription.access' => EnsureSubscriptionAllowsAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
