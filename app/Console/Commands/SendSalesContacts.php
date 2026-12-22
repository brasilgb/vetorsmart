<?php

namespace App\Console\Commands;

use App\Services\SalesCrm;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Landing page contacts that did not reach the CRM (VetorLeads) go back to the queue, for up to SalesCrm::RETRY_DAYS.
 */
#[Signature('sales:send-contacts')]
#[Description('Send again to the CRM the recent landing page contacts that did not arrive')]
class SendSalesContacts extends Command
{
    public function handle(SalesCrm $crm): int
    {
        $this->info("Contatos recolocados na fila: {$crm->requeuePending()}.");

        return self::SUCCESS;
    }
}
