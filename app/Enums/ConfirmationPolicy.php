<?php

namespace App\Enums;

/**
 * How a company confirms its appointments:
 *
 * - None: a booking is final; the customer can only cancel through the link.
 * - Manual: a booking made by the customer (site or assistant) waits for the team to confirm or refuse it, holding the
 *   time meanwhile; bookings made by the team are final.
 * - CustomerConfirmation: the customer confirms presence through the link of the e-mail and of the reminder.
 */
enum ConfirmationPolicy: string
{
    case None = 'none';
    case Manual = 'manual';
    case CustomerConfirmation = 'customer_confirmation';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Sem confirmação',
            self::Manual => 'Confirmação pela equipe',
            self::CustomerConfirmation => 'Cliente confirma',
        };
    }

    /**
     * Whether the customer is asked to confirm presence (link and reminder).
     */
    public function asksCustomer(): bool
    {
        return $this === self::CustomerConfirmation;
    }
}
