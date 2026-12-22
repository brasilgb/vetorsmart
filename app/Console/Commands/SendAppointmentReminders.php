<?php

namespace App\Console\Commands;

use App\Services\Operations\AppointmentConfirmation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reminders of upcoming appointments, by e-mail to the customer, with the signed link to confirm or cancel. The
 * scheduler runs it every fifteen minutes; each appointment is reminded once per start (see AppointmentConfirmation).
 */
#[Signature('appointments:remind
    {--hours= : How many hours before the start the reminder goes out (default: config platform.appointment_reminder_hours)}')]
#[Description('Send the reminder e-mail of the appointments starting within the reminder window')]
class SendAppointmentReminders extends Command
{
    public function handle(AppointmentConfirmation $confirmation): int
    {
        $hours = $this->option('hours') ?? config('platform.appointment_reminder_hours');

        if (! is_numeric($hours) || (int) $hours < 3 || (int) $hours > 72) {
            $this->error('Informe --hours entre 3 e 72.');

            return self::INVALID;
        }

        $sent = $confirmation->sendDueReminders((int) $hours);

        $this->info("Lembretes enviados: {$sent}.");

        return self::SUCCESS;
    }
}
