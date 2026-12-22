<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\AppointmentKind;
use App\Enums\AppointmentStatus;
use App\Enums\ConfirmationPolicy;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $service_request_id
 * @property int $professional_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property AppointmentKind $kind
 * @property string|null $visit_findings
 * @property string|null $cancelling_reason
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $customer_confirmed_at
 * @property Carbon|null $reminder_sent_at
 * @property Carbon|null $awaiting_team_at
 */
#[Fillable(['tenant_id', 'service_request_id', 'professional_id', 'starts_at', 'ends_at', 'status', 'kind', 'origin', 'cancelling_reason', 'cancelled_at', 'cancelled_by_user_id', 'created_by_user_id'])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * @return BelongsTo<ServiceRequest, $this>
     */
    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class);
    }

    /**
     * @return BelongsTo<Professional, $this>
     */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }

    /**
     * Check-in and check-out sent by the field app.
     *
     * @return HasMany<FieldCheck, $this>
     */
    public function fieldChecks(): HasMany
    {
        return $this->hasMany(FieldCheck::class)->orderBy('occurred_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'customer_confirmed_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'awaiting_team_at' => 'datetime',
            'status' => AppointmentStatus::class,
            'kind' => AppointmentKind::class,
        ];
    }

    /**
     * Booked by the customer and still waiting for the team to confirm it (policy "Confirmação pela equipe").
     */
    public function awaitsTeam(): bool
    {
        return $this->status->isActive() && $this->awaiting_team_at !== null;
    }

    public function isVisit(): bool
    {
        return $this->kind === AppointmentKind::Evaluation;
    }

    /**
     * How the appointment is named to the customer and the team: the service, or its technical visit.
     */
    public function title(?string $serviceName): string
    {
        $service = $serviceName ?? 'Atendimento';

        return $this->isVisit() ? 'Visita técnica · '.$service : $service;
    }

    /**
     * The customer's answer to an active appointment, for the panel: confirmed through the link, reminded and still
     * without an answer, or not yet reminded. Null for an appointment that is no longer active.
     *
     * @return array{key: string, label: string}|null
     */
    public function customerConfirmation(?ConfirmationPolicy $policy = null): ?array
    {
        if (! $this->status->isActive()) {
            return null;
        }

        if ($this->awaiting_team_at !== null) {
            return ['key' => 'awaiting_team', 'label' => 'Aguardando confirmação da equipe'];
        }

        if ($policy !== null && ! $policy->asksCustomer()) {
            return null;
        }

        return match (true) {
            $this->customer_confirmed_at !== null => ['key' => 'confirmed', 'label' => 'Cliente confirmou'],
            $this->reminder_sent_at !== null => ['key' => 'reminded', 'label' => 'Lembrete enviado, sem resposta'],
            default => ['key' => 'pending', 'label' => 'Aguardando confirmação do cliente'],
        };
    }
}
