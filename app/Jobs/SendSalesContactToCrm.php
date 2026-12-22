<?php

namespace App\Jobs;

use App\Models\SalesContact;
use App\Services\SalesCrm;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Sends one landing page contact to the CRM. Outages are retried; a definitive refusal is recorded at once.
 */
class SendSalesContactToCrm implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $contactId) {}

    public function handle(SalesCrm $crm): void
    {
        $contact = SalesContact::query()->find($this->contactId);

        if ($contact === null || $contact->crm_sent_at !== null || ! $crm->configured()) {
            return;
        }

        try {
            $crm->send($contact);
        } catch (RequestException $exception) {
            if ($exception->response->clientError() && $exception->response->status() !== 429) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }
    }

    /**
     * Only a short reason is stored: the request and the response may carry personal data or the token.
     */
    public function failed(?Throwable $exception): void
    {
        $status = $exception instanceof RequestException ? $exception->response->status() : null;

        SalesContact::query()->whereKey($this->contactId)->whereNull('crm_sent_at')->update(['crm_error' => match (true) {
            $status === 401, $status === 403 => 'O VetorLeads recusou o token de integração.',
            $status === 422 => 'O VetorLeads recusou os dados do contato.',
            $status !== null => "O VetorLeads respondeu com erro {$status}.",
            default => 'Sem conexão com o VetorLeads.',
        }]);
    }
}
