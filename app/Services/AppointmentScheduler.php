<?php

namespace App\Services;

use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\ConfirmationPolicy;
use App\Enums\QuoteStatus;
use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\ProfessionalBlock;
use App\Models\Quote;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Agenda rules: a professional can only take an appointment inside a working window, outside
 * blocks and other appointments, and only for a service they are enabled to perform.
 *
 * Every write locks the professional row first, so two operators booking the same professional
 * are serialised and the second one sees the first booking.
 */
class AppointmentScheduler
{
    /** Interval between suggested start times, in minutes. */
    private const int SLOT_STEP_MINUTES = 30;

    public function __construct(
        private AuditLogger $auditLogger,
        private OperationalNotifier $notifier,
    ) {}

    /**
     * Book a triaged request with a professional at a given start time. Without a kind, a service that requires
     * evaluation gets its technical visit until the request has an approved quote, and the service itself after that;
     * the service of such a request is never booked before an approved quote.
     *
     * @throws ValidationException
     */
    public function schedule(ServiceRequest $request, Professional $professional, CarbonImmutable $startsAt, ?User $actor, ?AppointmentKind $kind = null): Appointment
    {
        return DB::transaction(function () use ($request, $professional, $startsAt, $actor, $kind): Appointment {
            $request = ServiceRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ($request->status !== RequestStatus::Triaged || $request->service_id === null) {
                throw ValidationException::withMessages([
                    'status' => ['Só é possível agendar uma solicitação triada, com serviço definido.'],
                ]);
            }

            $service = Service::query()->forTenant($request->tenant_id)->whereKey($request->service_id)->firstOrFail();

            if (! $service->isAvailableForScheduling()) {
                throw ValidationException::withMessages([
                    'service_id' => ['Este serviço foi desativado. Reclassifique a solicitação antes de agendar.'],
                ]);
            }

            $kind ??= $this->suggestedKind($request, $service);

            if ($kind === AppointmentKind::Service && $service->requires_evaluation && ! $this->hasApprovedQuote($request)) {
                throw ValidationException::withMessages([
                    'kind' => ['Este serviço exige visita técnica antes. Agende a visita ou aguarde a aprovação da proposta.'],
                ]);
            }

            $professional = Professional::query()->forTenant($request->tenant_id)->whereKey($professional->getKey())->lockForUpdate()->firstOrFail();
            $tenant = Tenant::query()->whereKey($request->tenant_id)->firstOrFail();

            $endsAt = $this->endFor($service, $startsAt, $kind);
            $this->ensureBookable($tenant, $professional, $service, $startsAt, $endsAt, null);

            $appointment = Appointment::create([
                'tenant_id' => $request->tenant_id,
                'service_request_id' => $request->getKey(),
                'professional_id' => $professional->getKey(),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => AppointmentStatus::Scheduled,
                'kind' => $kind,
                'origin' => $request->origin->value,
                'created_by_user_id' => $actor?->getKey(),
            ]);

            // A booking made by the customer of a company that confirms its bookings waits for the team.
            $awaitsTeam = $actor === null && $tenant->confirmationPolicy() === ConfirmationPolicy::Manual;

            if ($awaitsTeam) {
                $appointment->forceFill(['awaiting_team_at' => now()])->save();
            }

            $request->professional_id = $professional->getKey();
            $request->save();
            $request->transitionTo(RequestStatus::Scheduled, $actor, ($kind === AppointmentKind::Evaluation ? 'Visita técnica agendada para ' : 'Agendado para ').$startsAt->setTimezone($tenant->timezone)->format('d/m/Y H:i').'.');

            $this->auditLogger->record('appointment.created', $request->tenant, $appointment, [
                'service_request_id' => $request->getKey(),
                'professional_id' => $professional->getKey(),
                'kind' => $kind->value,
                'awaiting_team' => $awaitsTeam,
            ], $actor);

            if ($awaitsTeam) {
                $this->notifier->appointmentAwaitingTeam($appointment);
            } else {
                $this->notifier->appointmentConfirmed($appointment, $actor);
            }

            return $appointment;
        });
    }

    /**
     * The team confirms a booking that was waiting for it: the customer then gets the confirmation e-mail. Confirming
     * twice changes nothing.
     *
     * @throws ValidationException
     */
    public function confirmByTeam(Appointment $appointment, User $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $actor): Appointment {
            $appointment = Appointment::query()->with('tenant')->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            if (! $appointment->status->isActive()) {
                throw ValidationException::withMessages(['appointment' => ['Este agendamento não está mais ativo.']]);
            }

            if ($appointment->awaiting_team_at === null) {
                return $appointment;
            }

            $appointment->forceFill(['awaiting_team_at' => null])->save();

            $this->auditLogger->record('appointment.team_confirmed', $appointment->tenant, $appointment, ['service_request_id' => $appointment->service_request_id], $actor);
            $this->notifier->appointmentConfirmed($appointment, $actor);

            return $appointment;
        });
    }

    /**
     * The kind a new appointment of the request gets by default: the technical visit while a service that requires
     * evaluation has no approved quote.
     */
    public function suggestedKind(ServiceRequest $request, ?Service $service): AppointmentKind
    {
        return $service !== null && $service->requires_evaluation && ! $this->hasApprovedQuote($request) ? AppointmentKind::Evaluation : AppointmentKind::Service;
    }

    /**
     * Record what the technical visit found. The visit is done and the request goes back to triage, ready for the quote;
     * the full findings stay on the appointment, and the history keeps them up to the size of its note.
     *
     * @throws ValidationException
     */
    public function completeVisit(Appointment $appointment, string $findings, User $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $findings, $actor): Appointment {
            $request = ServiceRequest::query()->whereKey($appointment->service_request_id)->lockForUpdate()->firstOrFail();
            $appointment = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            if (! $appointment->isVisit() || ! $appointment->status->isActive() || $request->status !== RequestStatus::Scheduled) {
                throw ValidationException::withMessages(['visit' => ['Esta visita técnica não está mais em aberto.']]);
            }

            $appointment->forceFill(['status' => AppointmentStatus::Completed, 'visit_findings' => $findings])->save();
            $request->transitionTo(RequestStatus::Triaged, $actor, Str::limit('Visita técnica realizada: '.$findings, 499, '…'));

            $this->auditLogger->record('appointment.visit_completed', $appointment->tenant, $appointment, [
                'service_request_id' => $request->getKey(),
            ], $actor);

            return $appointment;
        });
    }

    private function hasApprovedQuote(ServiceRequest $request): bool
    {
        return Quote::query()->where('service_request_id', $request->getKey())->where('status', QuoteStatus::Approved->value)->exists();
    }

    /**
     * Move an active appointment. The appointment itself is excluded from the conflict check.
     *
     * @throws ValidationException
     */
    public function reschedule(Appointment $appointment, CarbonImmutable $startsAt, User $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $startsAt, $actor): Appointment {
            $appointment = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            if (! $appointment->status->isActive()) {
                throw ValidationException::withMessages(['status' => ['Somente agendamentos ativos podem ser remarcados.']]);
            }

            $professional = Professional::query()->forTenant($appointment->tenant_id)->whereKey($appointment->professional_id)->lockForUpdate()->firstOrFail();
            $service = Service::query()->forTenant($appointment->tenant_id)->whereKey($appointment->serviceRequest->service_id)->firstOrFail();
            $tenant = Tenant::query()->whereKey($appointment->tenant_id)->firstOrFail();

            $endsAt = $this->endFor($service, $startsAt, $appointment->kind);
            $this->ensureBookable($tenant, $professional, $service, $startsAt, $endsAt, $appointment->getKey());

            $previousStart = $appointment->starts_at;
            // A new time needs a new answer from the customer and a new reminder: the earlier ones were about another time.
            // The team moving it also confirms it, when it was waiting for the team.
            $appointment->forceFill(['starts_at' => $startsAt, 'ends_at' => $endsAt, 'customer_confirmed_at' => null, 'reminder_sent_at' => null, 'awaiting_team_at' => null])->save();

            $this->auditLogger->record('appointment.rescheduled', $appointment->tenant, $appointment, [
                'from' => $previousStart->toIso8601String(),
                'to' => $startsAt->toIso8601String(),
            ], $actor);

            $this->notifier->appointmentConfirmed($appointment, $actor);

            return $appointment;
        });
    }

    /**
     * Cancel an active appointment. The request returns to triage so it can be booked again. Without an actor, the
     * customer cancelled it through the signed link (see AppointmentConfirmation).
     */
    public function cancel(Appointment $appointment, string $reason, ?User $actor): Appointment
    {
        return DB::transaction(function () use ($appointment, $reason, $actor): Appointment {
            $appointment = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            if (! $appointment->status->isActive()) {
                throw ValidationException::withMessages(['status' => ['Este agendamento não está ativo.']]);
            }

            $appointment->forceFill([
                'status' => AppointmentStatus::Cancelled,
                'cancelling_reason' => $reason,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor?->getKey(),
            ])->save();

            $request = ServiceRequest::query()->whereKey($appointment->service_request_id)->lockForUpdate()->firstOrFail();
            $request->transitionTo(RequestStatus::Triaged, $actor, 'Agendamento cancelado '.($actor === null ? 'pelo cliente' : 'por '.$actor->name).' em '.$appointment->tenant->toLocal(now())->format('d/m/Y H:i').': '.$reason);

            $this->auditLogger->record('appointment.cancelled', $appointment->tenant, $appointment, [
                'service_request_id' => $request->getKey(),
                'by' => $actor === null ? 'customer' : 'team',
            ], $actor);

            $this->notifier->appointmentCancelled($appointment, $actor);

            return $appointment;
        });
    }

    /**
     * Block a period of a professional. Periods that already hold an active appointment are refused.
     *
     * @throws ValidationException
     */
    public function block(Tenant $tenant, Professional $professional, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $reason, User $actor): ProfessionalBlock
    {
        return DB::transaction(function () use ($tenant, $professional, $startsAt, $endsAt, $reason, $actor): ProfessionalBlock {
            $professional = Professional::query()->forTenant($tenant)->whereKey($professional->getKey())->lockForUpdate()->firstOrFail();

            if ($this->appointmentOverlaps($professional, $startsAt, $endsAt, null, current: true)) {
                throw ValidationException::withMessages(['starts_at' => ['Há agendamentos ativos nesse período.']]);
            }

            $block = ProfessionalBlock::create([
                'tenant_id' => $tenant->getKey(),
                'professional_id' => $professional->getKey(),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'reason' => $reason,
            ]);

            $this->auditLogger->record('professional_block.created', $tenant, $block, [], $actor);

            return $block;
        });
    }

    /**
     * Start times that can be booked for a service with a professional on a given day, in steps
     * of SLOT_STEP_MINUTES. Calculated on the server from windows, blocks and appointments.
     * The day must be a local day in the tenant's timezone (see Tenant::startOfLocalDay), so the
     * working windows and the returned HH:MM values are local times.
     *
     * @return list<string> Times as HH:MM.
     */
    public function availableSlots(Professional $professional, Service $service, CarbonImmutable $day): array
    {
        if ($service->duration_minutes === null || ! $professional->isAvailableForScheduling()) {
            return [];
        }

        $slots = [];
        $now = CarbonImmutable::now();
        $buffer = $this->travelBuffer($professional->tenant_id);

        $windows = $professional->availabilities()
            ->where('weekday', $day->dayOfWeek)
            ->orderBy('start_time')
            ->get();

        foreach ($windows as $window) {
            $cursor = $day->setTimeFromTimeString($window->start_time);
            $limit = $day->setTimeFromTimeString($window->end_time);

            while ($cursor->addMinutes($service->duration_minutes)->lessThanOrEqualTo($limit)) {
                $end = $cursor->addMinutes($service->duration_minutes);

                if ($cursor->greaterThan($now) && ! $this->hasConflict($professional, $cursor->utc(), $end->utc(), null, buffer: $buffer)) {
                    $slots[] = $cursor->format('H:i');
                }

                $cursor = $cursor->addMinutes(self::SLOT_STEP_MINUTES);
            }
        }

        return array_values(array_unique($slots));
    }

    /**
     * @throws ValidationException
     */
    private function ensureBookable(Tenant $tenant, Professional $professional, Service $service, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreAppointmentId): void
    {
        if (! $professional->isAvailableForScheduling()) {
            throw ValidationException::withMessages(['professional_id' => ['Este profissional está inativo.']]);
        }

        $isLinked = $service->professionals()->whereKey($professional->getKey())->exists();

        if (! $isLinked) {
            throw ValidationException::withMessages(['professional_id' => ['Este profissional não executa o serviço escolhido.']]);
        }

        if (! $startsAt->isAfter(now())) {
            throw ValidationException::withMessages(['starts_at' => ['Escolha um horário futuro.']]);
        }

        if (! $tenant->toLocal($startsAt)->isSameDay($tenant->toLocal($endsAt))) {
            throw ValidationException::withMessages(['starts_at' => ['O atendimento precisa terminar no mesmo dia.']]);
        }

        if (! $this->fitsWorkingWindow($tenant, $professional, $startsAt, $endsAt)) {
            throw ValidationException::withMessages(['starts_at' => ['Horário fora da jornada do profissional.']]);
        }

        if ($this->hasConflict($professional, $startsAt, $endsAt, $ignoreAppointmentId, current: true)) {
            throw ValidationException::withMessages(['starts_at' => ['Este horário já está ocupado para o profissional.']]);
        }

        $buffer = $this->travelBuffer($tenant->getKey());

        if ($buffer > 0 && $this->appointmentOverlaps($professional, $startsAt->subMinutes($buffer), $endsAt->addMinutes($buffer), $ignoreAppointmentId)) {
            throw ValidationException::withMessages(['starts_at' => ["O profissional precisa de {$buffer} minutos de deslocamento entre um agendamento e outro."]]);
        }
    }

    private function endFor(Service $service, CarbonImmutable $startsAt, AppointmentKind $kind): CarbonImmutable
    {
        if ($kind === AppointmentKind::Evaluation) {
            return $startsAt->addMinutes(max(15, (int) config('platform.evaluation_visit_minutes', 60)));
        }

        if ($service->duration_minutes === null) {
            throw ValidationException::withMessages(['service_id' => ['Defina a duração do serviço antes de agendar.']]);
        }

        return $startsAt->addMinutes($service->duration_minutes);
    }

    /**
     * Working windows are stored as the tenant's local weekday and time, so the instant is read locally.
     */
    private function fitsWorkingWindow(Tenant $tenant, Professional $professional, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        $localStart = $tenant->toLocal($startsAt);
        $localEnd = $tenant->toLocal($endsAt);

        return $professional->availabilities()
            ->where('weekday', $localStart->dayOfWeek)
            ->where('start_time', '<=', $localStart->format('H:i:s'))
            ->where('end_time', '>=', $localEnd->format('H:i:s'))
            ->exists();
    }

    /**
     * $current must be true inside a transaction that holds the professional lock. Under REPEATABLE READ a plain
     * SELECT reads the snapshot taken when the transaction first read, which can predate a booking committed by
     * another session while this one was waiting for the lock. A locking read sees the latest committed rows.
     */
    /**
     * Blocks are compared with the exact times; other appointments also with the travel buffer around them.
     */
    private function hasConflict(Professional $professional, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreAppointmentId, bool $current = false, int $buffer = 0): bool
    {
        return $this->appointmentOverlaps($professional, $startsAt->subMinutes($buffer), $endsAt->addMinutes($buffer), $ignoreAppointmentId, $current)
            || ProfessionalBlock::query()
                ->where('professional_id', $professional->getKey())
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->when($current, fn ($query) => $query->lockForUpdate())
                ->exists();
    }

    private function travelBuffer(int $tenantId): int
    {
        return TenantSetting::query()->where('tenant_id', $tenantId)->first()?->travelBufferMinutes() ?? 0;
    }

    private function appointmentOverlaps(Professional $professional, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $ignoreAppointmentId, bool $current = false): bool
    {
        return Appointment::query()
            ->where('professional_id', $professional->getKey())
            ->where('status', AppointmentStatus::Scheduled->value)
            ->when($ignoreAppointmentId, fn ($query, int $id) => $query->whereKeyNot($id))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($current, fn ($query) => $query->lockForUpdate())
            ->exists();
    }
}
