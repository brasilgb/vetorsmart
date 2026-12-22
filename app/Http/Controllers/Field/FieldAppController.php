<?php

namespace App\Http\Controllers\Field;

use App\Enums\FieldCheckOutcome;
use App\Enums\FieldCheckType;
use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Field\StoreFieldCheckRequest;
use App\Models\Appointment;
use App\Services\Field\FieldAccess;
use App\Services\Field\FieldAssets;
use App\Services\Field\FieldCheckRecorder;
use App\Services\Field\FieldDay;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The field app (/campo), installed on the professional's phone. The page is a shell with no company data, so the
 * phone can keep it and open without a connection; the data comes apart, as JSON, and stays in the browser database.
 */
class FieldAppController extends Controller
{
    public function show(Request $request): View|SymfonyResponse
    {
        // Opened from the panel menu: the app is not an Inertia page, so the browser loads it whole.
        return $request->header('X-Inertia') ? Inertia::location(route('field.show')) : view('field');
    }

    /**
     * Identity of the signed-in person and the appointments to keep on the phone. The answer also renews the session
     * and carries its CSRF token, which the app needs to send what was recorded while offline.
     */
    public function data(Request $request, TenantContext $context, FieldAccess $access, FieldDay $day): JsonResponse
    {
        $tenant = $context->requireTenant();
        $user = $this->actor($request);
        $professional = $access->professionalFor($tenant->id, $user);
        $now = CarbonImmutable::now($tenant->timezone);

        return response()->json([
            'csrf_token' => $request->session()->token(),
            'owner_key' => $tenant->id.':'.$user->id,
            'user' => $user->name,
            'company' => $tenant->settings?->business_name ?: $tenant->name,
            'panel' => ! $context->hasRoleIn([TenantRole::Field]),
            'professional' => $professional === null ? null : ['id' => $professional->id, 'name' => $professional->name],
            'today' => $now->format('Y-m-d'),
            'synced_at' => $now->toIso8601String(),
            'appointments' => $professional === null ? [] : $day->for($tenant, $professional),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreFieldCheckRequest $request, TenantContext $context, FieldAccess $access, FieldCheckRecorder $recorder, int $appointment): JsonResponse
    {
        $tenant = $context->requireTenant();
        $user = $this->actor($request);
        $professional = $access->professionalFor($tenant->id, $user) ?? throw new AuthorizationException('Seu usuário não está mais ligado a um profissional.');
        $record = Appointment::query()->forTenant($tenant)->where('professional_id', $professional->getKey())->whereKey($appointment)->firstOrFail();

        $type = FieldCheckType::from($request->string('type')->value());
        $outcome = $type === FieldCheckType::CheckOut ? FieldCheckOutcome::from($request->string('outcome')->value()) : null;
        $note = $request->string('note')->trim()->value();

        if ($outcome === FieldCheckOutcome::NotPerformed && $record->isVisit()) {
            throw ValidationException::withMessages(['outcome' => ['Uma visita técnica fica concluída ou pendente.']]);
        }

        if ($note === '' && $outcome !== null && ($outcome !== FieldCheckOutcome::Completed || $record->isVisit())) {
            throw ValidationException::withMessages(['note' => ['Escreva o que aconteceu no local.']]);
        }

        $check = $recorder->record($record, $professional, $user, [
            'client_uuid' => $request->string('client_uuid')->value(),
            'type' => $type,
            'occurred_at' => $request->occurredAt(),
            'outcome' => $outcome,
            'note' => $note === '' ? null : $note,
            'latitude' => $request->filled('latitude') ? $request->float('latitude') : null,
            'longitude' => $request->filled('longitude') ? $request->float('longitude') : null,
            'accuracy_meters' => $request->filled('accuracy_meters') ? $request->integer('accuracy_meters') : null,
        ]);

        return response()->json(['conflict' => $check->conflict], $check->wasRecentlyCreated ? 201 : 200);
    }

    public function manifest(): JsonResponse
    {
        return response()->json([
            'id' => '/campo',
            'name' => 'VetorSmart Campo',
            'short_name' => 'Campo',
            'description' => 'Agenda do dia, check-in e check-out do profissional de campo.',
            'lang' => 'pt-BR',
            'start_url' => '/campo',
            'scope' => '/campo',
            'display' => 'standalone',
            'orientation' => 'portrait',
            'background_color' => '#F8FAFC',
            'theme_color' => '#0B1220',
            'icons' => [
                ['src' => '/images/campo-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/images/campo-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/images/campo-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)->header('Content-Type', 'application/manifest+json');
    }

    /**
     * The service worker: a small module that imports the built worker and states which files to keep. Its content
     * changes with every build, and that is what makes the phone fetch the new version.
     */
    public function worker(FieldAssets $assets): Response
    {
        abort_unless($assets->available(), 404);

        $options = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        return response(
            'import '.json_encode($assets->worker(), $options).";\n"
            .'self.FIELD_ASSETS = '.json_encode(['version' => $assets->version(), 'files' => $assets->files()], $options).";\n",
            200,
            ['Content-Type' => 'text/javascript; charset=utf-8', 'Service-Worker-Allowed' => '/campo', 'Cache-Control' => 'no-cache'],
        );
    }
}
