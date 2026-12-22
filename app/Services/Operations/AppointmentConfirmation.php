<?php

namespace App\Services\Operations;

use App\Enums\AppointmentStatus;
use App\Enums\TenantStatus;
use App\Models\Appointment;
use App\Services\AppointmentScheduler;
use App\Services\AuditLogger;
use App\Services\OperationalNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The customer's side of an appointment: the reminder before it, and the answer through the signed link (confirm or
 * cancel). The customer never logs in; the link is the only credential and it is bound to the appointment's start.
 */
class AppointmentConfirmation
{
    /**
     * Never remind an appointment that starts sooner than this: there would be no time left to free the slot.
     */
    public const int MIN_LEAD_MINUTES = 120;

    /**
     * Never remind an appointment booked or moved this recently: its confirmation e-mail has just gone out.
     */
    public const int RECENT_BOOKING_MINUTES = 120;

    public function __construct(
        private AppointmentScheduler $scheduler,
        private OperationalNotifier $notifier,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * Whether the customer can still answer: the appointment is active and has not started.
     */
    public function isOpen(Appointment $appointment): bool
    {
        return $appointment->status->isActive() && $appointment->starts_at->isFuture() && $appointment->tenant?->status === TenantStatus::Active;
    }

    /**
     * The customer confirmed through the link. Confirming twice changes nothing and notifies once.
     *
     * @throws ValidationException
     */
    public function confirm(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment): Appointment {
            $appointment = Appointment::query()->with('tenant')->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->isOpen($appointment)) {
                throw ValidationException::withMessages(['appointment' => 'Este agendamento não pode mais ser confirmado.']);
            }

            if ($appointment->awaitsTeam()) {
                throw ValidationException::withMessages(['appointment' => 'Este horário ainda aguarda a confirmação da empresa.']);
            }

            if ($appointment->customer_confirmed_at !== null) {
                return $appointment;
            }

            $appointment->forceFill(['customer_confirmed_at' => now()])->save();

            $this->auditLogger->record('appointment.customer_confirmed', $appointment->tenant, $appointment, ['service_request_id' => $appointment->service_request_id]);
            $this->notifier->appointmentCustomerConfirmed($appointment);

            return $appointment;
        });
    }

    /**
     * The customer cancelled through the link: the same cancellation as in the agenda, without an actor, so the request
     * returns to triage and the team is told.
     *
     * @throws ValidationException
     */
    public function cancel(Appointment $appointment, ?string $reason): Appointment
    {
        if (! $this->isOpen($appointment)) {
            throw ValidationException::withMessages(['appointment' => 'Este agendamento não pode mais ser cancelado por aqui. Fale com a empresa.']);
        }

        $reason = trim((string) $reason);

        return $this->scheduler->cancel($appointment, $reason === '' ? 'Cancelado pelo cliente pelo link do lembrete.' : $reason, null);
    }

    /**
     * Send the due reminders: active appointments of active companies that start within the window, were not booked or
     * moved just now, were not reminded yet, and whose customer receives the company's e-mails. Each appointment is
     * claimed with a conditional update before its reminder is queued, so overlapping runs never send twice.
     *
     * @return int reminders queued
     */
    public function sendDueReminders(int $hoursBefore): int
    {
        $sent = 0;

        Appointment::query()
            ->with(['tenant.settings', 'serviceRequest.customer'])
            ->where('status', AppointmentStatus::Scheduled)
            ->whereNull('reminder_sent_at')
            // A booking the team has not confirmed yet is not reminded: the customer still waits for that answer.
            ->whereNull('awaiting_team_at')
            ->where('starts_at', '>', now()->addMinutes(self::MIN_LEAD_MINUTES))
            ->where('starts_at', '<=', now()->addHours($hoursBefore))
            ->where('updated_at', '<=', now()->subMinutes(self::RECENT_BOOKING_MINUTES))
            ->whereHas('tenant', fn ($query) => $query->where('status', TenantStatus::Active))
            ->orderBy('id')
            ->chunkById(200, function ($appointments) use (&$sent): void {
                foreach ($appointments as $appointment) {
                    if (! $this->notifier->reachesCustomer($appointment->tenant, $appointment->serviceRequest?->customer)) {
                        continue;
                    }

                    $claimed = Appointment::query()->whereKey($appointment->getKey())->whereNull('reminder_sent_at')
                        ->where('starts_at', $appointment->starts_at)
                        ->update(['reminder_sent_at' => now()]) === 1;

                    if ($claimed) {
                        $appointment->reminder_sent_at = Carbon::now();
                        $this->notifier->appointmentReminder($appointment);
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
