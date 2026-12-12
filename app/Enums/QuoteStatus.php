<?php

namespace App\Enums;

/**
 * Lifecycle of a quote. A draft is edited by the team only; once sent, its items are frozen and the customer answers
 * through the signed link (or the team records the answer). "Expired" is not stored: a sent quote past its validity is
 * presented as expired and can no longer be approved (see Quote::isExpired()).
 */
enum QuoteStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Rascunho',
            self::Sent => 'Enviada, aguardando o cliente',
            self::Approved => 'Aprovada',
            self::Rejected => 'Recusada',
            self::Cancelled => 'Cancelada',
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }
}
