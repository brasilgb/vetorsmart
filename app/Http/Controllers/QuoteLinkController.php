<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Models\QuoteItem;
use App\Services\Operations\QuoteLink;
use App\Services\Operations\QuoteService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The customer's page of a quote, reached through the signed link of the e-mail or of a message the team sent. The
 * signature is checked by the route before anything is read; the stamp ties the link to the sending of the quote. The
 * page shows only what was sent to the customer, and keeps the record of the decision (moment and address).
 */
class QuoteLinkController extends Controller
{
    public function __construct(private QuoteLink $links, private QuoteService $quotes) {}

    public function show(int $quote, int $stamp): Response
    {
        $record = $this->find($quote, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        $tenant = $record->tenant;
        $open = $record->awaitsCustomer();
        $settings = $tenant->settings;

        return response()->view('quote.customer', [
            'business' => $settings?->business_name ?: $tenant->name,
            'accent' => $settings?->brandAccent() ?? '#2563EB',
            'contact' => array_values(array_filter([
                filled($settings?->whatsapp) ? 'WhatsApp '.$settings->whatsapp : null,
                $tenant->phone,
                $tenant->email,
            ])),
            'customer' => $record->serviceRequest?->customer?->name,
            'number' => $record->number,
            'sentAt' => $tenant->toLocal($record->sent_at)->format('d/m/Y'),
            'validUntil' => $record->valid_until->format('d/m/Y'),
            'items' => $record->items->map(fn (QuoteItem $item): array => [
                'description' => $item->description,
                'quantity' => str_replace('.', ',', rtrim(rtrim((string) $item->quantity, '0'), '.')),
                'unit' => Money::format($item->unit_price_cents),
                'total' => Money::format($item->total_cents),
            ])->all(),
            'subtotal' => Money::format($record->subtotal_cents),
            'discount' => $record->discount_cents > 0 ? Money::format($record->discount_cents) : null,
            'total' => Money::format($record->total_cents),
            'notes' => $record->notes,
            'state' => $record->presentedStatus()['key'],
            'decidedAt' => $record->decided_at === null ? null : $tenant->toLocal($record->decided_at)->format('d/m/Y \à\s H:i'),
            'approveUrl' => $open ? $this->links->approve($record) : null,
            'rejectUrl' => $open ? $this->links->reject($record) : null,
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }

    public function approve(Request $request, int $quote, int $stamp): RedirectResponse|Response
    {
        $record = $this->find($quote, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        $request->validate(['agree' => ['accepted']], ['agree.accepted' => 'Marque a caixa para confirmar que leu e aprova a proposta.']);

        try {
            $this->quotes->approve($record, null, $request->ip());
        } catch (ValidationException) {
            return redirect()->to($this->links->show($record));
        }

        return redirect()->to($this->links->show($record))->with('quote_status', 'approved');
    }

    public function reject(Request $request, int $quote, int $stamp): RedirectResponse|Response
    {
        $record = $this->find($quote, $stamp);

        if ($record === null) {
            return $this->unavailable();
        }

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']], ['reason.max' => 'Escreva o motivo em até 500 caracteres.'])['reason'] ?? null;

        try {
            $this->quotes->reject($record, $reason, null, $request->ip());
        } catch (ValidationException) {
            return redirect()->to($this->links->show($record));
        }

        return redirect()->to($this->links->show($record))->with('quote_status', 'rejected');
    }

    private function find(int $quote, int $stamp): ?Quote
    {
        $record = Quote::query()
            ->with(['tenant.settings', 'serviceRequest.customer:id,name', 'items'])
            ->find($quote);

        return $record === null || $record->tenant === null || ! $this->links->matches($record, $stamp) ? null : $record;
    }

    private function unavailable(): Response
    {
        return response()->view('quote.customer', ['state' => 'unavailable'], 404)->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
