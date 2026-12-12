<?php

namespace App\Http\Controllers\Site;

use App\Enums\RequestOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Site\StoreSiteServiceRequest;
use App\Models\Service;
use App\Services\Assistant\AssistantOperations;
use App\Services\Location\VisitorMunicipality;
use App\Services\Portal\PortalReferral;
use App\Services\ServiceRequestService;
use App\Services\Websites\CampaignTags;
use App\Services\Websites\OnlineService;
use App\Services\Websites\PublicSiteContext;
use App\Services\Websites\SegmentTheme;
use App\Services\Websites\SiteBooking;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Solicitar atendimento" of a public company site: the visitor leaves name, phone and what they need, and the
 * request enters the company's triage queue with origin "Site público" (or "Portal Regional" when the visit arrived
 * through a signed portal link, recorded on the server by PortalReferral; the browser cannot claim it). The page is
 * never indexed. It is rate limited
 * per visitor and company, has a hidden trap field for robots, and confirms only after the request is saved. The
 * visitor never sees any record of the company beyond the published site.
 */
class SiteRequestController extends Controller
{
    /**
     * Seconds a person needs at least to fill the form.
     */
    public const int MIN_SECONDS_TO_FILL = 3;

    public function __construct(private PublicSiteContext $sites) {}

    public function show(Request $request, PortalReferral $referral, CampaignTags $campaignTags, VisitorMunicipality $visitorMunicipality, OnlineService $online, SiteBooking $booking): Response
    {
        $site = $this->sites->forRequest($request) ?? abort(404);
        $referral->capture($request, $site['tenant']);
        $campaignTags->capture($request, $site['tenant']);
        $visitorMunicipality->capture($request, $site['tenant']);
        $content = $site['content'];
        $services = $content['services'] ?? [];
        $chosen = $request->integer('servico');
        $municipality = $visitorMunicipality->current($request, $site['tenant']);
        $location = is_array($content['location'] ?? null) ? $content['location'] : [];
        // Coverage declared by the company: its base and the municipalities it serves (empty for versions published
        // before the service area existed, which then skip the coverage check).
        $coverage = array_values(array_filter([is_array($location['base'] ?? null) && ! empty($location['served']) ? $location['base'] : null, ...(array) ($location['served'] ?? [])], 'is_array'));
        $onlineMode = $online->mode($site['tenant']);

        return response()->view('website.solicitar', [
            'content' => $content,
            'theme' => SegmentTheme::for($content['segment_slug'] ?? null),
            'services' => $services,
            'chosen' => in_array($chosen, $this->publishedServiceIds($content), true) ? $chosen : null,
            'home' => $site['on_host'] ? $site['base'].'/' : $site['base'],
            'action' => $site['base'].'/solicitar',
            'assistant' => $onlineMode !== null ? $site['base'].'/atendimento' : null,
            'onlineLabel' => $onlineMode === 'schedule' ? 'Agendar online' : 'Atendimento online',
            'municipality' => $municipality,
            'coverage' => $coverage,
            'sent' => (bool) $request->session()->get('site_request_sent', false),
            'bookedSlot' => $request->session()->get('site_request_slot'),
            'bookable' => $booking->bookableServiceIds($site['tenant'], $this->publishedServiceIds($content)),
            'slotsUrl' => $site['base'].'/solicitar/horarios',
            'firstDay' => $site['tenant']->toLocal(now())->format('Y-m-d'),
            'lastDay' => $site['tenant']->toLocal(now())->addDays(SiteBooking::DAYS_AHEAD)->format('Y-m-d'),
            // One token per form shown: a second send of the same form (double click, reload, slow network) is recognised.
            'sendToken' => is_string(old('envio')) && preg_match('/^[A-Za-z0-9]{40}$/', old('envio')) === 1 ? old('envio') : Str::random(40),
            'homolog' => $site['tenant']->isHomolog(),
            // When the form was shown, sealed: a send seconds later is a robot (see isTooFast).
            'startedAt' => Crypt::encryptString((string) now()->getTimestamp()),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Free times of a published, bookable service on a day, for the time picker of the form. Only times: never who.
     */
    public function slots(Request $request, SiteBooking $booking): JsonResponse
    {
        $site = $this->sites->forRequest($request) ?? abort(404);
        $tenant = $site['tenant'];
        $serviceId = $request->integer('servico');
        $day = $booking->day($tenant, $request->query('data') === null ? null : (string) $request->query('data'));
        $bookable = in_array($serviceId, $booking->bookableServiceIds($tenant, $this->publishedServiceIds($site['content'])), true);
        $service = $bookable ? Service::query()->forTenant($tenant)->whereKey($serviceId)->first() : null;

        $times = $service === null || $day === null ? [] : $booking->times($tenant, $service, $day);

        return response()->json(['times' => $times])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store');
    }

    public function store(StoreSiteServiceRequest $request, AssistantOperations $operations, ServiceRequestService $requests, PortalReferral $referral, CampaignTags $campaignTags, VisitorMunicipality $visitorMunicipality, SiteBooking $booking): RedirectResponse
    {
        $site = $this->sites->forRequest($request) ?? abort(404);
        // Attribution comes only from the arrival recorded on the server; any "origem" sent by the browser is ignored.
        $fromPortal = $referral->fromPortal($request, $site['tenant']);
        $back = redirect()->to($site['base'].'/solicitar');

        // A filled trap field, or a form sent faster than a person can, is a robot: it sees the same confirmation, and
        // nothing is saved.
        if (filled($request->validated('website')) || $this->isTooFast($request->validated('inicio'))) {
            return $back->with('site_request_sent', true);
        }

        $tenant = $site['tenant'];
        $serviceId = (int) $request->validated('service_id');
        $service = ! in_array($serviceId, $this->publishedServiceIds($site['content']), true) ? null : Service::query()->forTenant($tenant)->where('active', true)->whereKey($serviceId)->first();

        $description = trim(implode("\n", array_filter([
            $service !== null ? 'Serviço de interesse: '.$service->name : null,
            (string) $request->validated('description'),
            filled($request->validated('email')) ? 'E-mail informado: '.$request->validated('email') : null,
        ])));

        // The origin is the attribution of the visit (verified portal link); the company always comes from the address.
        $origin = $fromPortal ? RequestOrigin::Portal : RequestOrigin::PublicSite;
        // Campaign tags of the visit (first touch, kept on the server); complementary only, never a portal proof.
        $campaign = $campaignTags->current($request, $tenant);
        // The municipality the visitor confirmed in the form (only the registry code is kept, never a position).
        $municipality = $request->municipality();

        if ($municipality !== null) {
            $visitorMunicipality->remember($request, $tenant, $municipality);
        }

        // A chosen time counts only for a service that offers times on the site, inside the booking window.
        $slotDay = $service !== null && filled($request->validated('preferred_time')) && in_array($service->getKey(), $booking->bookableServiceIds($tenant, [$service->getKey()]), true)
            ? $booking->day($tenant, $request->validated('preferred_date'))
            : null;

        if ($slotDay === null && filled($request->validated('preferred_time'))) {
            return $back->withInput($request->except('website'))->withErrors(['preferred_time' => 'Escolha um dia e horário da lista.']);
        }

        $slotTime = $slotDay === null ? null : (string) $request->validated('preferred_time');

        $register = fn (): int => DB::transaction(function () use ($tenant, $request, $operations, $requests, $service, $description, $origin, $campaign, $municipality, $booking, $slotDay, $slotTime): int {
            $customer = $operations->findOrCreateCustomer($tenant, trim((string) $request->validated('name')), (string) $request->phoneDigits());

            $serviceRequest = $requests->create($tenant, ['customer_id' => $customer->getKey(), 'description' => $description, 'campaign' => $campaign, 'municipality_id' => $municipality?->id], null, $origin);

            if ($service !== null) {
                try {
                    $serviceRequest = $requests->triage($serviceRequest, ['service_id' => $service->getKey()], null);
                } catch (ValidationException) {
                    // The service cannot be scheduled now: the request stays in the queue for the team to triage.
                }
            }

            if ($slotDay !== null && $slotTime !== null && $service !== null) {
                $booking->book($tenant, $serviceRequest, $service, $slotDay, $slotTime);
            }

            return (int) $serviceRequest->getKey();
        });

        $token = $request->validated('envio');
        $slotLabel = $slotDay === null ? null : ucfirst($slotDay->locale('pt_BR')->isoFormat('dddd, DD/MM')).' às '.$slotTime;

        try {
            if (! is_string($token)) {
                $register();

                return $back->with('site_request_sent', true)->with('site_request_slot', $slotLabel);
            }
        } catch (ValidationException $exception) {
            return $back->withInput($request->except('website'))->withErrors($exception->errors());
        }

        // The same form sent again creates nothing new. The token is marked as used only after the request is saved, so
        // a failed attempt can be sent again and never yields a confirmation without a record.
        $key = 'site-request:'.$tenant->getKey().':'.hash('sha256', $token);
        $lock = Cache::lock($key.':lock', 15);

        try {
            $lock->block((int) config('platform.site_request_lock_wait', 10));
        } catch (LockTimeoutException) {
            return $back->withInput($request->except('website'))->withErrors(['envio' => 'Sua solicitação ainda está sendo registrada. Aguarde alguns segundos e tente novamente.']);
        }

        try {
            if (! Cache::has($key)) {
                Cache::put($key, $register(), now()->addHours(2));
            }
        } catch (ValidationException $exception) {
            return $back->withInput($request->except('website'))->withErrors($exception->errors());
        } finally {
            $lock->release();
        }

        return $back->with('site_request_sent', true)->with('site_request_slot', $slotLabel);
    }

    /**
     * Whether the form came back too soon after it was shown, or with a stamp that was not issued here. A form without the
     * stamp (an older page) is accepted; the other protections still apply.
     */
    private function isTooFast(mixed $stamp): bool
    {
        if (! is_string($stamp) || $stamp === '') {
            return false;
        }

        try {
            $shownAt = (int) Crypt::decryptString($stamp);
        } catch (DecryptException) {
            return true;
        }

        return now()->getTimestamp() - $shownAt < self::MIN_SECONDS_TO_FILL;
    }

    /**
     * Ids of the services in the published version. Versions published before the service id was stored have none, so
     * a visitor choice there is simply not linked.
     *
     * @param  array<string, mixed>  $content
     * @return list<int>
     */
    private function publishedServiceIds(array $content): array
    {
        $ids = [];

        foreach ((array) ($content['services'] ?? []) as $service) {
            if (is_array($service) && is_int($service['id'] ?? null)) {
                $ids[] = $service['id'];
            }
        }

        return $ids;
    }
}
