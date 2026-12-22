<?php

namespace App\Services\Operations;

use App\Enums\QuoteStatus;
use App\Enums\RequestStatus;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\ServiceRequestEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OperationalNotifier;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotes of a service request.
 *
 * A draft is edited freely by the team. Sending freezes it, numbers it for the customer and supersedes any other quote
 * of the same request still waiting for an answer, so a request never has two open quotes. The customer approves or
 * rejects it through the signed link, or the team records the answer it got by phone. An approved quote sends a request
 * that was only received to triage, so it can be booked. Totals are always computed here, in integer cents.
 *
 * @phpstan-type QuoteData array{items: list<array{service_id: int|null, description: string, quantity: string, unit_price_cents: int}>, discount_cents: int, valid_until: string, notes: string|null}
 */
class QuoteService
{
    public const int DEFAULT_VALIDITY_DAYS = 15;

    public function __construct(private AuditLogger $auditLogger, private OperationalNotifier $notifier) {}

    /**
     * @param  QuoteData  $data
     *
     * @throws ValidationException
     */
    public function create(ServiceRequest $request, array $data, User $actor): Quote
    {
        if (! $request->status->isOpen()) {
            throw ValidationException::withMessages(['quote' => 'Esta solicitação está encerrada e não recebe novas propostas.']);
        }

        return DB::transaction(function () use ($request, $data, $actor): Quote {
            // The company row serializes the numbering: two quotes created at once never take the same number.
            Tenant::query()->whereKey($request->tenant_id)->lockForUpdate()->firstOrFail();
            $number = (int) Quote::query()->forTenant($request->tenant_id)->max('number') + 1;

            $quote = Quote::create([
                'tenant_id' => $request->tenant_id,
                'service_request_id' => $request->getKey(),
                'number' => $number,
                'status' => QuoteStatus::Draft,
                'valid_until' => $data['valid_until'],
                'notes' => $data['notes'],
                'created_by_user_id' => $actor->getKey(),
            ]);

            $this->fill($quote, $data);
            $this->event($request, 'Proposta nº '.$number.' criada em rascunho ('.Money::format($quote->total_cents).').', $actor);
            $this->auditLogger->record('quote.created', $request->tenant, $quote, ['number' => $number, 'total_cents' => $quote->total_cents], $actor);

            return $quote;
        });
    }

    /**
     * @param  QuoteData  $data
     *
     * @throws ValidationException
     */
    public function update(Quote $quote, array $data, User $actor): Quote
    {
        return DB::transaction(function () use ($quote, $data, $actor): Quote {
            $quote = $this->locked($quote);

            if (! $quote->status->isEditable()) {
                throw ValidationException::withMessages(['quote' => 'Somente uma proposta em rascunho pode ser alterada. Crie uma nova versão.']);
            }

            $quote->forceFill(['valid_until' => $data['valid_until'], 'notes' => $data['notes']]);
            $this->fill($quote, $data);
            $this->auditLogger->record('quote.updated', $quote->tenant, $quote, ['total_cents' => $quote->total_cents], $actor);

            return $quote;
        });
    }

    /**
     * Send a draft to the customer. Its validity must not have passed, and any other quote of the request still waiting
     * for an answer is cancelled as superseded.
     *
     * @throws ValidationException
     */
    public function send(Quote $quote, User $actor): Quote
    {
        return DB::transaction(function () use ($quote, $actor): Quote {
            $quote = $this->locked($quote);
            $request = ServiceRequest::query()->whereKey($quote->service_request_id)->lockForUpdate()->firstOrFail();

            if ($quote->status !== QuoteStatus::Draft) {
                throw ValidationException::withMessages(['quote' => 'Esta proposta já foi enviada.']);
            }

            if (! $request->status->isOpen()) {
                throw ValidationException::withMessages(['quote' => 'Esta solicitação está encerrada.']);
            }

            if ($quote->items()->count() === 0 || $quote->total_cents === 0) {
                throw ValidationException::withMessages(['quote' => 'Inclua ao menos um item com valor antes de enviar.']);
            }

            if ($quote->valid_until->toDateString() < $request->tenant->toLocal(now())->toDateString()) {
                throw ValidationException::withMessages(['valid_until' => 'A validade já passou. Ajuste a data antes de enviar.']);
            }

            Quote::query()->forTenant($quote->tenant_id)
                ->where('service_request_id', $quote->service_request_id)
                ->where('status', QuoteStatus::Sent)
                ->whereKeyNot($quote->getKey())
                ->get()
                ->each(fn (Quote $previous) => $previous->forceFill(['status' => QuoteStatus::Cancelled, 'decided_at' => now(), 'decision_reason' => 'Substituída pela proposta nº '.$quote->number.'.'])->save());

            $quote->forceFill(['status' => QuoteStatus::Sent, 'sent_at' => now(), 'sent_by_user_id' => $actor->getKey()])->save();

            $this->event($request, 'Proposta nº '.$quote->number.' enviada ao cliente ('.Money::format($quote->total_cents).', válida até '.$quote->valid_until->format('d/m/Y').').', $actor);
            $this->auditLogger->record('quote.sent', $quote->tenant, $quote, ['number' => $quote->number, 'total_cents' => $quote->total_cents], $actor);
            $this->notifier->quoteSent($quote, $actor);

            return $quote;
        });
    }

    /**
     * The customer approved: through the link (no actor, with the address it came from) or by phone, recorded by the team.
     *
     * @throws ValidationException
     */
    public function approve(Quote $quote, ?User $actor, ?string $ip = null): Quote
    {
        return $this->decide($quote, QuoteStatus::Approved, null, $actor, $ip);
    }

    /**
     * @throws ValidationException
     */
    public function reject(Quote $quote, ?string $reason, ?User $actor, ?string $ip = null): Quote
    {
        $reason = trim((string) $reason);

        return $this->decide($quote, QuoteStatus::Rejected, $reason === '' ? null : $reason, $actor, $ip);
    }

    /**
     * Withdraw a draft or a sent quote. Answered quotes stay as they are: they are the record of the decision.
     *
     * @throws ValidationException
     */
    public function cancel(Quote $quote, User $actor): Quote
    {
        return DB::transaction(function () use ($quote, $actor): Quote {
            $quote = $this->locked($quote);

            if (! in_array($quote->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)) {
                throw ValidationException::withMessages(['quote' => 'Esta proposta já foi respondida e não pode ser cancelada.']);
            }

            $quote->forceFill(['status' => QuoteStatus::Cancelled, 'decided_at' => now(), 'decided_by_user_id' => $actor->getKey(), 'decision_reason' => 'Cancelada pela empresa.'])->save();

            $this->event($quote->serviceRequest, 'Proposta nº '.$quote->number.' cancelada.', $actor);
            $this->auditLogger->record('quote.cancelled', $quote->tenant, $quote, [], $actor);

            return $quote;
        });
    }

    /**
     * A new draft with the same items and conditions, for a quote that needs changes after it was sent, rejected or
     * expired. The validity starts again from today.
     *
     * @throws ValidationException
     */
    public function revise(Quote $quote, User $actor): Quote
    {
        $quote->loadMissing(['items', 'serviceRequest', 'tenant']);

        return $this->create($quote->serviceRequest, [
            'items' => $quote->items->map(fn (QuoteItem $item): array => [
                'service_id' => $item->service_id,
                'description' => $item->description,
                'quantity' => (string) $item->quantity,
                'unit_price_cents' => $item->unit_price_cents,
            ])->values()->all(),
            'discount_cents' => $quote->discount_cents,
            'valid_until' => $this->defaultValidUntil($quote->tenant),
            'notes' => $quote->notes,
        ], $actor);
    }

    /**
     * Last valid day of a new quote, in the company's time zone.
     */
    public function defaultValidUntil(Tenant $tenant): string
    {
        return $tenant->toLocal(now())->addDays(self::DEFAULT_VALIDITY_DAYS)->toDateString();
    }

    /**
     * @throws ValidationException
     */
    private function decide(Quote $quote, QuoteStatus $status, ?string $reason, ?User $actor, ?string $ip): Quote
    {
        return DB::transaction(function () use ($quote, $status, $reason, $actor, $ip): Quote {
            $quote = $this->locked($quote);
            $request = ServiceRequest::query()->whereKey($quote->service_request_id)->lockForUpdate()->firstOrFail();

            if (! $quote->awaitsCustomer()) {
                throw ValidationException::withMessages(['quote' => $quote->isExpired()
                    ? 'Esta proposta venceu. Peça uma nova proposta à empresa.'
                    : 'Esta proposta não está aguardando resposta.']);
            }

            $quote->forceFill([
                'status' => $status,
                'decided_at' => now(),
                'decided_by_user_id' => $actor?->getKey(),
                'decision_reason' => $reason,
                'decision_ip' => $actor === null ? $ip : null,
            ])->save();

            $who = $actor === null ? 'pelo cliente' : 'pelo cliente (registrado por '.$actor->name.')';
            $verb = $status === QuoteStatus::Approved ? 'aprovada' : 'recusada';
            $this->event($request, 'Proposta nº '.$quote->number.' '.$verb.' '.$who.'.'.($reason ? ' Motivo: '.$reason : ''), $actor);

            // An approved quote is what was missing to book a request that was only received.
            if ($status === QuoteStatus::Approved && $request->status === RequestStatus::Requested) {
                $request->transitionTo(RequestStatus::Triaged, $actor, 'Proposta nº '.$quote->number.' aprovada: pronta para agendar.');
            }

            $this->auditLogger->record('quote.'.$verb.'_by_customer', $quote->tenant, $quote, ['number' => $quote->number, 'recorded_by_team' => $actor !== null], $actor);
            $this->notifier->quoteDecided($quote, $actor);

            return $quote;
        });
    }

    /**
     * Replace the items of a quote and recompute its totals. Services must belong to the quote's company and be active.
     *
     * @param  QuoteData  $data
     *
     * @throws ValidationException
     */
    private function fill(Quote $quote, array $data): void
    {
        $serviceIds = array_values(array_unique(array_filter(array_map(fn (array $item): ?int => $item['service_id'], $data['items']))));
        $known = $serviceIds === [] ? [] : Service::query()->forTenant($quote->tenant_id)->where('active', true)->whereIn('id', $serviceIds)->pluck('id')->all();

        if (count($known) !== count($serviceIds)) {
            throw ValidationException::withMessages(['items' => 'Um dos serviços escolhidos não está disponível.']);
        }

        $quote->items()->delete();
        $subtotal = 0;

        foreach (array_values($data['items']) as $position => $item) {
            $total = self::lineTotal($item['quantity'], $item['unit_price_cents']);
            $subtotal += $total;

            QuoteItem::create([
                'tenant_id' => $quote->tenant_id,
                'quote_id' => $quote->getKey(),
                'service_id' => $item['service_id'],
                'description' => $item['description'],
                'quantity' => $item['quantity'],
                'unit_price_cents' => $item['unit_price_cents'],
                'total_cents' => $total,
                'position' => $position,
            ]);
        }

        if ($data['discount_cents'] > $subtotal) {
            throw ValidationException::withMessages(['discount' => 'O desconto não pode ser maior que a soma dos itens.']);
        }

        $quote->forceFill([
            'subtotal_cents' => $subtotal,
            'discount_cents' => $data['discount_cents'],
            'total_cents' => $subtotal - $data['discount_cents'],
        ])->save();
    }

    /**
     * Quantity (up to two decimals, "1,5" or "1.5") times the unit price, rounded half up to the cent, without floats.
     */
    public static function lineTotal(string $quantity, int $unitPriceCents): int
    {
        $hundredths = Money::parse(str_replace('.', ',', $quantity)) ?? 0;

        return intdiv($hundredths * $unitPriceCents + 50, 100);
    }

    private function locked(Quote $quote): Quote
    {
        return Quote::query()->with(['tenant', 'serviceRequest'])->whereKey($quote->getKey())->lockForUpdate()->firstOrFail();
    }

    private function event(ServiceRequest $request, string $note, ?User $actor): void
    {
        ServiceRequestEvent::create([
            'tenant_id' => $request->tenant_id,
            'service_request_id' => $request->getKey(),
            'type' => 'quote',
            'note' => $note,
            'user_id' => $actor?->getKey(),
        ]);
    }
}
