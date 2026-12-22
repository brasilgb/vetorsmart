<?php

namespace App\Services\Websites;

use App\Models\Appointment;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Services\AppointmentScheduler;
use App\Services\Assistant\AssistantOperations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Choosing a time in the request form of a public site. Only services that can really be booked offer times: active,
 * with a duration, without a technical visit first, and done by an active professional with working hours. The free
 * times are the scheduler's (working hours, blocks, other appointments and the travel buffer); the visitor sees only
 * times, never the team. The booking is checked again by the scheduler when the form is sent.
 */
class SiteBooking
{
    public const int DAYS_AHEAD = 30;

    public function __construct(
        private AssistantOperations $operations,
        private AppointmentScheduler $scheduler,
    ) {}

    /**
     * Ids, among the given published services, of those that offer times on the site.
     *
     * @param  list<int>  $serviceIds
     * @return list<int>
     */
    public function bookableServiceIds(Tenant $tenant, array $serviceIds): array
    {
        if ($serviceIds === []) {
            return [];
        }

        return array_values(DB::table('services')
            ->where('services.tenant_id', $tenant->getKey())
            ->whereIn('services.id', $serviceIds)
            ->where('services.active', true)
            ->where('services.requires_evaluation', false)
            ->whereNotNull('services.duration_minutes')
            ->whereExists(fn ($linked) => $linked->selectRaw('1')
                ->from('professional_services')
                ->join('professionals', 'professionals.id', '=', 'professional_services.professional_id')
                ->whereColumn('professional_services.service_id', 'services.id')
                ->where('professionals.active', true)
                ->whereExists(fn ($availability) => $availability->selectRaw('1')
                    ->from('professional_availabilities')
                    ->whereColumn('professional_availabilities.professional_id', 'professionals.id')))
            ->orderBy('services.id')
            ->pluck('services.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * The local day a visitor asked for, when it is within the booking window (today up to DAYS_AHEAD days).
     */
    public function day(Tenant $tenant, ?string $date): ?CarbonImmutable
    {
        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $tenant->timezone);
        $today = $tenant->toLocal(now())->startOfDay();

        return $day === null || $day->lessThan($today) || $day->greaterThan($today->addDays(self::DAYS_AHEAD)) ? null : $day;
    }

    /**
     * Free start times (HH:MM) of the service on a local day, across its professionals.
     *
     * @return list<string>
     */
    public function times(Tenant $tenant, Service $service, CarbonImmutable $day): array
    {
        $times = array_values(array_unique(array_column($this->operations->availableSlots($tenant, $service, $day), 'time')));
        sort($times);

        return $times;
    }

    /**
     * Book the chosen time for a triaged request, with the first professional free at that time. Called inside the
     * transaction that creates the request: when the time is gone, nothing of the request is kept.
     *
     * @throws ValidationException
     */
    public function book(Tenant $tenant, ServiceRequest $request, Service $service, CarbonImmutable $day, string $time): Appointment
    {
        $option = collect($this->operations->availableSlots($tenant, $service, $day))->firstWhere('time', $time);
        $professional = $option === null ? null : $service->professionals()->whereKey($option['professional_id'])->first();

        if ($professional === null) {
            throw ValidationException::withMessages(['preferred_time' => 'Este horário acabou de ser ocupado. Escolha outro horário.']);
        }

        try {
            return $this->scheduler->schedule($request, $professional, CarbonImmutable::parse($option['starts_at']), null);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['preferred_time' => 'Este horário acabou de ser ocupado. Escolha outro horário.']);
        }
    }
}
