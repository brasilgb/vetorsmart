<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Field\StoreFieldAccessRequest;
use App\Models\Professional;
use App\Services\Field\FieldAccess;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Access of a professional to the field app. It creates or suspends a login, so it asks for the permissions of the
 * team screen besides the ones of the professional.
 */
class ProfessionalAccessController extends Controller
{
    public function store(StoreFieldAccessRequest $request, TenantContext $context, FieldAccess $access, int $professional): RedirectResponse
    {
        $record = $this->authorized($context, $professional);

        if ($request->filled('user_id')) {
            $access->linkExisting($record, $request->integer('user_id'), $this->actor($request));
        } else {
            $access->createLogin($record, $request->string('access_email')->value(), $request->string('password')->value(), $this->actor($request));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acesso ao aplicativo liberado.']);

        return to_route('tenant.professionals.edit', ['professional' => $record->getKey()]);
    }

    public function destroy(Request $request, TenantContext $context, FieldAccess $access, int $professional): RedirectResponse
    {
        $record = $this->authorized($context, $professional);

        $access->remove($record, $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acesso ao aplicativo removido.']);

        return to_route('tenant.professionals.edit', ['professional' => $record->getKey()]);
    }

    private function authorized(TenantContext $context, int $professionalId): Professional
    {
        $tenant = $context->requireTenant();
        $record = Professional::query()->forTenant($tenant)->whereKey($professionalId)->firstOrFail();

        $this->authorize('update', $record);
        Gate::authorize('assignRole', [$tenant, TenantRole::Field]);

        return $record;
    }
}
