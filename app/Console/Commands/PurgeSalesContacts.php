<?php

namespace App\Console\Commands;

use App\Models\SalesContact;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Retention of the landing page contacts. Without --execute it only reports. With --execute, as the scheduler runs it
 * once SALES_CONTACT_RETENTION_DELETION=true, it removes the contacts sent before the retention period.
 */
#[Signature('sales:purge-contacts {--execute : Remove the expired contacts instead of only reporting them}')]
#[Description('Report (default) or remove landing page contacts older than the retention period')]
class PurgeSalesContacts extends Command
{
    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $months = (int) config('platform.sales_contacts.retention_months');

        if ($months < 1) {
            $this->error('SALES_CONTACT_RETENTION_MONTHS deve ser 1 ou mais.');

            return self::FAILURE;
        }

        if ($execute && ! config('platform.sales_contacts.retention_deletion_enabled')) {
            $this->error('Exclusão desativada: defina SALES_CONTACT_RETENTION_DELETION=true.');

            return self::FAILURE;
        }

        $expired = SalesContact::query()->where('created_at', '<', now()->subMonthsNoOverflow($months));
        $total = $execute ? (int) $expired->delete() : $expired->count();

        $this->line(sprintf(
            '[sales:purge-contacts] %s em %s: %d contato(s) com mais de %d meses%s.',
            $execute ? 'exclusão' : 'simulação',
            now()->toDateTimeString(),
            $total,
            $months,
            $execute ? ' excluído(s)' : '; nada foi removido',
        ));

        return self::SUCCESS;
    }
}
