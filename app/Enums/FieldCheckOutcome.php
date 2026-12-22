<?php

namespace App\Enums;

/**
 * How the professional left the site, informed at the check-out.
 */
enum FieldCheckOutcome: string
{
    case Completed = 'completed';
    case NotPerformed = 'not_performed';

    /** Something is left to solve: the appointment stays open and the office decides the next step. */
    case Pending = 'pending';

    public function label(): string
    {
        return match ($this) {
            self::Completed => 'Concluído',
            self::NotPerformed => 'Não realizado',
            self::Pending => 'Ficou pendente',
        };
    }
}
