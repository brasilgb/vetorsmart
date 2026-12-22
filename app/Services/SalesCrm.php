<?php

namespace App\Services;

use App\Jobs\SendSalesContactToCrm;
use App\Models\SalesContact;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Delivery of the landing page contacts to the commercial CRM (VetorLeads). The contact is already stored here before
 * it is sent, so a CRM outage never loses it nor disturbs the visitor.
 */
class SalesCrm
{
    /**
     * Days during which the scheduler keeps retrying a contact that did not arrive.
     */
    public const int RETRY_DAYS = 7;

    public function configured(): bool
    {
        return str_starts_with((string) config('services.vetorleads.url'), 'https://') && filled(config('services.vetorleads.token'));
    }

    public function queue(SalesContact $contact): void
    {
        if ($this->configured()) {
            SendSalesContactToCrm::dispatch($contact->id)->afterCommit();
        }
    }

    /**
     * @return int contacts put back in the queue
     */
    public function requeuePending(): int
    {
        if (! $this->configured()) {
            return 0;
        }

        $pending = SalesContact::query()
            ->whereNull('crm_sent_at')
            ->whereBetween('created_at', [now()->subDays(self::RETRY_DAYS), now()->subHour()])
            ->pluck('id');

        $pending->each(fn (int $id) => SendSalesContactToCrm::dispatch($id));

        return $pending->count();
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     */
    public function send(SalesContact $contact): void
    {
        $digits = preg_replace('/\D+/', '', (string) $contact->phone) ?? '';
        $validPhone = strlen($digits) >= 10 && strlen($digits) <= 13;

        Http::baseUrl((string) config('services.vetorleads.url'))
            ->withToken((string) config('services.vetorleads.token'))
            ->acceptJson()
            ->timeout(10)
            ->connectTimeout(5)
            ->withoutRedirecting()
            ->post('/api/leads/forms', [
                // Sending the same identifier again never creates a second lead in the CRM.
                'external_id' => "vetorsmart-{$contact->id}-{$contact->created_at?->getTimestamp()}",
                'product' => 'vetorsmart',
                'name' => $contact->name,
                'email' => $contact->email,
                'whatsapp' => $validPhone ? $digits : null,
                'company' => $contact->company_name,
                'message' => $contact->message.($contact->phone !== null && ! $validPhone ? "\nTelefone informado: {$contact->phone}" : ''),
                'page_url' => route('home'),
            ])
            ->throwUnlessStatus(fn (int $status): bool => $status === 200 || $status === 201);

        $contact->update(['crm_sent_at' => now(), 'crm_error' => null]);
    }
}
