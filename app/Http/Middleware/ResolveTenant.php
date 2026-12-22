<?php

namespace App\Http\Middleware;

use App\Enums\TenantRole;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the authenticated user's active tenant to the request. The tenant is
 * taken from the server-side session and validated against memberships; the
 * request input is never used to pick a tenant here.
 */
class ResolveTenant
{
    public function __construct(
        private TenantResolver $resolver,
        private TenantContext $context,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();

        $membership = $this->resolver->resolve($user, $request->session()->get('current_tenant_id'));

        if ($membership === null) {
            if (! $request->expectsJson() && $user->isRootAdmin()) {
                return redirect()->route('rootadmin.dashboard');
            }

            return $this->denyWithoutCompany($request);
        }

        $request->session()->put('current_tenant_id', $membership->tenant_id);

        if ($membership->role === TenantRole::Field && ! $request->routeIs('field.*')) {
            return $this->sendToFieldApp($request);
        }

        $this->context->set($membership);

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }

    /**
     * A field professional reaches only the field app. The refusal lives here, on every company route, so a new panel
     * screen is closed to them without having to remember it.
     */
    private function sendToFieldApp(Request $request): Response
    {
        if (! $request->isMethod('GET') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
            abort(403, 'Seu acesso é somente ao aplicativo de campo.');
        }

        // The field app is not an Inertia page: an Inertia visit becomes a full page load.
        return $request->header('X-Inertia') ? Inertia::location(route('field.show')) : redirect()->route('field.show');
    }

    /**
     * The signed-in user has no active company (suspended company, inactive membership or none at all).
     *
     * Browsers get a page that explains the situation and offers to sign out. An Inertia visit is turned
     * into a full page load of the same address, so that page is not shown inside the error overlay.
     */
    private function denyWithoutCompany(Request $request): Response
    {
        if ($request->expectsJson()) {
            abort(403, 'Nenhuma empresa ativa disponível para este usuário.');
        }

        if ($request->isMethod('GET') && $request->header('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        return response()->view('errors.no-active-company', status: 403);
    }
}
