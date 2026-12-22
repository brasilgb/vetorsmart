<?php

namespace App\Services\Operations;

use App\Models\Appointment;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\URL;

/**
 * The customer's link to an appointment: a signed address on the platform domain where the customer confirms or
 * cancels it, with no login. The signature covers the appointment and its start, so a link stops working when the
 * appointment moves to another time (the stamp no longer matches) and expires when the appointment starts.
 *
 * Signed as a relative path and served from the public address, so it validates behind the proxy whatever host the
 * request reaches the application with.
 */
class AppointmentLink
{
    public function show(Appointment $appointment): string
    {
        return $this->signed('appointment.customer.show', $appointment);
    }

    public function confirm(Appointment $appointment): string
    {
        return $this->signed('appointment.customer.confirm', $appointment);
    }

    public function cancel(Appointment $appointment): string
    {
        return $this->signed('appointment.customer.cancel', $appointment);
    }

    /**
     * A WhatsApp conversation with the customer, opened by the team in its own WhatsApp, with the reminder and the link
     * already written. Nothing is sent by the platform. Null without a usable Brazilian number.
     */
    public function whatsapp(Appointment $appointment, ?string $number, string $business, string $service, string $when): ?string
    {
        return WhatsApp::url($number, "Olá! Aqui é da {$business}. Lembrete do seu atendimento ({$service}) em {$when}. "
            .'Confirme sua presença ou cancele por este link: '.$this->show($appointment));
    }

    /**
     * Whether the stamp of a link still names the appointment's current start.
     */
    public function matches(Appointment $appointment, int $stamp): bool
    {
        return $appointment->starts_at->getTimestamp() === $stamp;
    }

    private function signed(string $route, Appointment $appointment): string
    {
        $path = URL::temporarySignedRoute(
            $route,
            $appointment->starts_at,
            ['appointment' => $appointment->getKey(), 'stamp' => $appointment->starts_at->getTimestamp()],
            absolute: false,
        );

        return config('platform.public_url').$path;
    }
}
