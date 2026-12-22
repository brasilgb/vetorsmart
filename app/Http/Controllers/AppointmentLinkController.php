<?php

namespace App\Http\Controllers;

use App\Http\Requests\Site\CancelAppointmentByCustomerRequest;
use App\Models\Appointment;
use App\Services\Operations\AppointmentConfirmation;
use App\Services\Operations\AppointmentLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The customer's page of an appointment, reached through the signed link of the confirmation and reminder e-mails (or
 * a message the team sent). The signature is checked by the route before anything is read; the appointment is then
 * looked up by id and refused when the link names an earlier start. The page never shows the company's internal
 * records, only what the customer was already told.
 */
class AppointmentLinkController extends Controller
{
    public function __construct(private AppointmentLink $links, private AppointmentConfirmation $confirmation) {}

    public function show(int $appointment, int $stamp): Response
    {
        $record = $this->find($appointment, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        $tenant = $record->tenant;
        $when = $tenant->toLocal($record->starts_at);
        $open = $this->confirmation->isOpen($record);

        return response()->view('appointment.customer', [
            'business' => $tenant->settings?->business_name ?: $tenant->name,
            'accent' => $tenant->settings?->brandAccent() ?? '#2563EB',
            'contact' => array_values(array_filter([
                filled($tenant->settings?->whatsapp) ? 'WhatsApp '.$tenant->settings->whatsapp : null,
                $tenant->phone,
                $tenant->email,
            ])),
            'service' => $record->title($record->serviceRequest?->service?->name),
            'professional' => $record->professional?->name,
            'date' => $when->translatedFormat('l, d/m/Y'),
            'time' => $when->format('H:i'),
            'state' => match (true) {
                ! $record->status->isActive() => 'cancelled',
                ! $open => 'closed',
                $record->awaitsTeam() => 'awaiting_team',
                $record->customer_confirmed_at !== null || ! $tenant->confirmationPolicy()->asksCustomer() => 'confirmed',
                default => 'pending',
            },
            'asksCustomer' => $tenant->confirmationPolicy()->asksCustomer(),
            'confirmUrl' => $open && ! $record->awaitsTeam() && $tenant->confirmationPolicy()->asksCustomer() ? $this->links->confirm($record) : null,
            'cancelUrl' => $open ? $this->links->cancel($record) : null,
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirm(int $appointment, int $stamp): RedirectResponse|Response
    {
        $record = $this->find($appointment, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        try {
            $this->confirmation->confirm($record);
        } catch (ValidationException) {
            return redirect()->to($this->links->show($record));
        }

        return redirect()->to($this->links->show($record))->with('appointment_status', 'confirmed');
    }

    public function cancel(CancelAppointmentByCustomerRequest $request, int $appointment, int $stamp): RedirectResponse|Response
    {
        $record = $this->find($appointment, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        try {
            $this->confirmation->cancel($record, $request->validated('reason'));
        } catch (ValidationException) {
            return redirect()->to($this->links->show($record));
        }

        return redirect()->to($this->links->show($record))->with('appointment_status', 'cancelled');
    }

    private function find(int $appointment, int $stamp): ?Appointment
    {
        $record = Appointment::query()
            ->with(['tenant.settings', 'serviceRequest.service', 'professional'])
            ->find($appointment);

        return $record === null || $record->tenant === null || ! $this->links->matches($record, $stamp) ? null : $record;
    }

    /**
     * The same answer for a missing appointment and for a link to an earlier time, so the page reveals nothing.
     */
    private function unavailable(): Response
    {
        return response()->view('appointment.customer', ['state' => 'unavailable'], 404)->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
