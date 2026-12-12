<?php

namespace App\Console\Commands;

use App\Enums\DomainKind;
use App\Enums\DomainStatus;
use App\Models\TenantDomain;
use App\Services\Websites\WebsiteDomainService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('domains:recheck')]
#[Description('Verifica de novo o registro TXT dos domínios próprios verificados')]
class RecheckCustomDomains extends Command
{
    public function handle(WebsiteDomainService $domains): int
    {
        $checked = 0;
        $lost = 0;

        TenantDomain::query()
            ->with('tenant')
            ->where('kind', DomainKind::Custom->value)
            ->where('status', DomainStatus::Verified->value)
            ->where(fn ($query) => $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subHours(20)))
            ->chunkById(100, function ($batch) use ($domains, &$checked, &$lost): void {
                foreach ($batch as $domain) {
                    try {
                        $checked++;

                        if (! $domains->recheck($domain)) {
                            $lost++;
                        }
                    } catch (Throwable $exception) {
                        Log::warning('Falha ao verificar domínio próprio.', ['domain_id' => $domain->getKey(), 'error' => $exception->getMessage()]);
                    }
                }
            });

        $this->info("Domínios verificados: {$checked}. Deixaram de servir o site: {$lost}.");

        return self::SUCCESS;
    }
}
