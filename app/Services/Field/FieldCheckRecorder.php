<?php

namespace App\Services\Field;

use App\Enums\AppointmentStatus;
use App\Enums\FieldCheckOutcome;
use App\Enums\FieldCheckType;
use App\Enums\RequestStatus;
use App\Models\Appointment;
use App\Models\FieldCheck;
use App\Models\Professional;
use App\Models\ServiceRequest;
use App\Models\ServiceRequestEvent;
use App\Models\User;
use App\Services\AppointmentScheduler;
use App\Services\ServiceRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores what the field app sends. The professional may have been offline for hours, so a record is a fact about the
 * past: it is always kept, and it moves the request only when the workflow still allows it. When the office changed
 * the appointment meanwhile, the record stays with the reason (conflict) and the office decides.
 *
 * Sending the same record again (the phone lost the answer) changes nothing.
 */
class FieldCheckRecorder
{
    public function __construct(
        private ServiceRequestService $requests,
        private AppointmentScheduler $scheduler,
    ) {}

    /**
     * @param  array{client_uuid: string, type: FieldCheckType, occurred_at: CarbonImmutable, outcome?: FieldCheckOutcome|null, note?: string|null, latitude?: float|null, longitude?: float|null, accuracy_meters?: int|null}  $data
     *
     * @throws ValidationException
     */
    public function record(Appointment $appointment, Professional $professional, User $actor, array $data): FieldCheck
    {
        return DB::transaction(function () use ($appointment, $professional, $actor, $data): FieldCheck {
            // The request first and the appointment after, the order the workflow uses, so two writers never deadlock.
            $request = ServiceRequest::query()->whereKey($appointment->service_request_id)->lockForUpdate()->firstOrFail();
            $appointment = Appointment::query()->whereKey($appointment->getKey())->lockForUpdate()->firstOrFail();

            $checks = FieldCheck::query()->where('appointment_id', $appointment->getKey())->get();
            $existing = $checks->firstWhere('type', $data['type']);

            if ($existing !== null) {
                return $existing;
            }

            $occurredAt = $data['occurred_at'];

            if ($data['type'] === FieldCheckType::CheckOut) {
                $checkIn = $checks->firstWhere('type', FieldCheckType::CheckIn);

                if ($checkIn === null) {
                    throw ValidationException::withMessages(['type' => ['Faça o check-in antes do check-out.']]);
                }

                $occurredAt = $occurredAt->max($checkIn->occurred_at);
            }

            $check = FieldCheck::create([
                'tenant_id' => $appointment->tenant_id,
                'appointment_id' => $appointment->getKey(),
                'professional_id' => $professional->getKey(),
                'user_id' => $actor->getKey(),
                'client_uuid' => $data['client_uuid'],
                'type' => $data['type'],
                'outcome' => $data['type'] === FieldCheckType::CheckOut ? ($data['outcome'] ?? null) : null,
                'note' => $data['note'] ?? null,
                'occurred_at' => $occurredAt,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'accuracy_meters' => $data['accuracy_meters'] ?? null,
            ]);

            ServiceRequestEvent::create([
                'tenant_id' => $appointment->tenant_id,
                'service_request_id' => $request->getKey(),
                'type' => 'field_check',
                'note' => $this->describe($check, $appointment, $professional),
                'user_id' => $actor->getKey(),
            ]);

            try {
                $this->apply($check, $appointment, $request, $actor);
            } catch (ValidationException $refusal) {
                $check->forceFill(['conflict' => str($refusal->getMessage())->limit(480)->value()])->save();
            }

            return $check;
        }, attempts: 3);
    }

    /**
     * Move the request along the existing workflow.
     *
     * @throws ValidationException
     */
    private function apply(FieldCheck $check, Appointment $appointment, ServiceRequest $request, User $actor): void
    {
        if ($appointment->status !== AppointmentStatus::Scheduled) {
            throw ValidationException::withMessages(['status' => ['O agendamento já estava como "'.$appointment->status->label().'" quando o registro chegou.']]);
        }

        if ($check->type === FieldCheckType::CheckIn) {
            // A technical visit has no start: only its result is recorded. A service may have been started in the panel.
            if (! $appointment->isVisit() && $request->status !== RequestStatus::InProgress) {
                $this->requests->start($request, $actor);
            }

            return;
        }

        match ($check->outcome) {
            FieldCheckOutcome::Completed => $appointment->isVisit()
                ? $this->scheduler->completeVisit($appointment, (string) $check->note, $actor)
                : $this->requests->complete($request, $actor),
            FieldCheckOutcome::NotPerformed => $this->requests->markNotPerformed($request, (string) $check->note, $actor),
            FieldCheckOutcome::Pending, null => null,
        };
    }

    private function describe(FieldCheck $check, Appointment $appointment, Professional $professional): string
    {
        $parts = [
            $check->type->label().' de '.$professional->name.' em '.$appointment->tenant->toLocal($check->occurred_at)->format('d/m/Y H:i'),
            $check->outcome?->label(),
            $check->note,
        ];

        return str(implode(' · ', array_filter($parts)))->limit(480)->value();
    }
}
