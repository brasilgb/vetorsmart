<?php

namespace App\Enums;

/**
 * What an appointment is for: the service itself, or the technical visit that evaluates it before the quote (services
 * marked "requires evaluation").
 */
enum AppointmentKind: string
{
    case Service = 'service';
    case Evaluation = 'evaluation';

    public function label(): string
    {
        return match ($this) {
            self::Service => 'Atendimento',
            self::Evaluation => 'Visita técnica',
        };
    }
}
