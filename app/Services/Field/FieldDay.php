<?php

namespace App\Services\Field;

use App\Enums\AppointmentStatus;
use App\Enums\FieldCheckType;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\FieldCheck;
use App\Models\Professional;
use App\Models\Tenant;
use App\Support\WhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the professional takes to the street: today's and tomorrow's appointments, plus earlier ones still open after a
 * check-in. The phone keeps this list to work without a connection, so it carries only what the visit needs.
 */
class FieldDay
{
    /** Days ahead kept on the phone, today included. */
    public const int DAYS = 2;

    /**
     * @return list<array<string, mixed>>
     */
    public function for(Tenant $tenant, Professional $professional): array
    {
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();

        return array_values(Appointment::query()
            ->forTenant($tenant)
            ->where('professional_id', $professional->getKey())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $days) => $days
                    ->where('starts_at', '>=', $today->utc())
                    ->where('starts_at', '<', $today->addDays(self::DAYS)->utc()))
                ->orWhere(fn (Builder $open) => $open
                    ->where('starts_at', '<', $today->utc())
                    ->where('status', AppointmentStatus::Scheduled->value)
                    ->whereHas('fieldChecks', fn (Builder $checks) => $checks->where('type', FieldCheckType::CheckIn->value))
                    ->whereDoesntHave('fieldChecks', fn (Builder $checks) => $checks->where('type', FieldCheckType::CheckOut->value))))
            ->with(['serviceRequest.customer', 'serviceRequest.service:id,name', 'fieldChecks'])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Appointment $appointment): array => $this->item($appointment, $tenant))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function item(Appointment $appointment, Tenant $tenant): array
    {
        $request = $appointment->serviceRequest;
        $customer = $request?->customer;
        $starts = $tenant->toLocal($appointment->starts_at);
        $address = $this->address($customer);
        $phone = $customer->phone ?? $customer?->whatsapp;

        return [
            'id' => $appointment->id,
            'date' => $starts->format('Y-m-d'),
            'time' => $starts->format('H:i'),
            'ends' => $tenant->toLocal($appointment->ends_at)->format('H:i'),
            'title' => $appointment->title($request?->service?->name),
            'is_visit' => $appointment->isVisit(),
            'status' => $appointment->status->value,
            'status_label' => $appointment->status->label(),
            'awaiting_team' => $appointment->awaitsTeam(),
            'description' => $request?->description,
            'customer' => $customer?->name,
            'phone' => $phone,
            'whatsapp_url' => WhatsApp::url($customer->whatsapp ?? $customer?->phone, 'Olá! Aqui é da '.($tenant->settings?->business_name ?: $tenant->name).'. Estou a caminho do seu atendimento.'),
            'address' => $address,
            'route_url' => $address === null ? null : 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($address),
            'check_in' => $this->check($appointment, FieldCheckType::CheckIn, $tenant),
            'check_out' => $this->check($appointment, FieldCheckType::CheckOut, $tenant),
        ];
    }

    /**
     * @return array{at: string, outcome: string|null, conflict: string|null}|null
     */
    private function check(Appointment $appointment, FieldCheckType $type, Tenant $tenant): ?array
    {
        $check = $appointment->fieldChecks->first(fn (FieldCheck $check): bool => $check->type === $type);

        return $check === null ? null : [
            'at' => $tenant->toLocal($check->occurred_at)->format('H:i'),
            'outcome' => $check->outcome?->value,
            'conflict' => $check->conflict,
        ];
    }

    private function address(?Customer $customer): ?string
    {
        if ($customer === null || blank($customer->address)) {
            return null;
        }

        return implode(', ', array_filter([$customer->address, implode(' - ', array_filter([$customer->city, $customer->state]))]));
    }
}
