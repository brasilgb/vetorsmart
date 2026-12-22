<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Services\Tenancy\CancelledCompanyErasure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Erasure of the data of cancelled companies (see CancelledCompanyErasure).
 *
 * Without --execute this is a simulation: it lists who would be warned and who would be erased, and changes nothing.
 * With --execute it sends the warnings and erases what is due. That needs PLATFORM_COMPANY_ERASURE=true and billing in
 * force.
 */
#[Signature('companies:erase-cancelled
    {--execute : Warn and erase instead of only reporting}
    {--tenant= : Limit to one company, by id}')]
#[Description('Report (default) or erase the data of companies cancelled past the retention period')]
class EraseCancelledCompanies extends Command
{
    public function handle(CancelledCompanyErasure $erasure): int
    {
        $execute = (bool) $this->option('execute');
        $tenant = $this->option('tenant');

        if ($tenant !== null && ! ctype_digit((string) $tenant)) {
            $this->error('Informe o número da empresa.');

            return self::FAILURE;
        }

        if ($execute && ! $erasure->inForce()) {
            $this->error('Exclusão desativada. Ela exige PLATFORM_COMPANY_ERASURE=true e a cobrança em vigor.');

            return self::FAILURE;
        }

        if (($unclassified = $erasure->unclassifiedTables()) !== []) {
            $this->error('Tabelas sem regra de exclusão: '.implode(', ', $unclassified).'. Classifique em CancelledCompanyErasure.');

            return self::FAILURE;
        }

        $tenantId = $tenant === null ? null : (int) $tenant;
        $toWarn = $erasure->toWarn($tenantId);
        $toErase = $erasure->toErase($tenantId);

        if (! $execute) {
            $this->list('Avisar', $toWarn);
            $this->list('Apagar', $toErase);
            $this->line(sprintf('[companies:erase-cancelled] simulação em %s: %d empresa(s) a avisar e %d a apagar. Nada foi alterado.', now()->toDateTimeString(), $toWarn->count(), $toErase->count()));

            return self::SUCCESS;
        }

        $warned = $toWarn->filter(fn (Subscription $subscription): bool => $erasure->warn($subscription))->count();
        $erased = 0;
        $failed = 0;

        foreach ($toErase as $subscription) {
            // One company that fails is rolled back alone and does not stop the others.
            try {
                $counts = $erasure->erase($subscription);
            } catch (Throwable $exception) {
                report($exception);
                $this->error("Empresa #{$subscription->tenant_id}: a exclusão falhou e foi desfeita.");
                $failed++;

                continue;
            }

            if ($counts !== null) {
                $this->line("Empresa #{$subscription->tenant_id}: ".array_sum($counts).' registro(s) apagado(s).');
                $erased++;
            }
        }

        $erasure->sweepImages();
        $this->line(sprintf('[companies:erase-cancelled] execução em %s: %d empresa(s) avisada(s), %d apagada(s), %d falha(s).', now()->toDateTimeString(), $warned, $erased, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Collection<int, Subscription>  $subscriptions
     */
    private function list(string $action, Collection $subscriptions): void
    {
        foreach ($subscriptions as $subscription) {
            $this->line("{$action}: #{$subscription->tenant_id} {$subscription->tenant->name}, cancelada em {$subscription->cancelled_at?->format('d/m/Y')}.");
        }
    }
}
