<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\PriceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Operations\SaveQuoteRequest;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Services\Operations\QuoteService;
use App\Services\Tenancy\TenantContext;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Quotes of a service request in the panel: the editor of a draft and the actions along its life (send, record the
 * customer's answer, cancel, new version). The company always comes from the session; a quote or request of another
 * company is a plain 404.
 */
class QuoteController extends Controller
{
    public function create(TenantContext $context, QuoteService $quotes, int $serviceRequest): Response
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('manage', $record);
        $record->loadMissing(['service', 'customer:id,name']);

        $service = $record->service;
        $price = $service !== null && $service->price !== null && $service->price_type !== PriceType::OnRequest ? (int) round(((float) $service->price) * 100) : null;

        return $this->editor($context, $record, null, [
            'items' => [[
                'service_id' => $service?->id === null ? '' : (string) $service->id,
                'description' => $service->name ?? '',
                'quantity' => '1',
                'unit_price' => $price === null ? '' : Money::plain($price),
            ]],
            'discount' => '',
            'valid_until' => $quotes->defaultValidUntil($context->requireTenant()),
            'notes' => '',
        ]);
    }

    public function store(SaveQuoteRequest $request, TenantContext $context, QuoteService $quotes, int $serviceRequest): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('manage', $record);

        $quote = $quotes->create($record, $request->quoteData(), $this->actor($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Proposta nº '.$quote->number.' salva em rascunho. Revise e envie ao cliente.']);

        return to_route('tenant.requests.show', ['serviceRequest' => $record->getKey()]);
    }

    public function edit(TenantContext $context, int $quote): Response|RedirectResponse
    {
        $record = $this->findQuote($context, $quote);
        $this->authorize('manage', $record->serviceRequest);

        if (! $record->status->isEditable()) {
            return to_route('tenant.requests.show', ['serviceRequest' => $record->service_request_id]);
        }

        return $this->editor($context, $record->serviceRequest, $record, [
            'items' => array_values($record->items->map(fn (QuoteItem $item): array => [
                'service_id' => $item->service_id === null ? '' : (string) $item->service_id,
                'description' => $item->description,
                'quantity' => str_replace('.', ',', rtrim(rtrim((string) $item->quantity, '0'), '.')),
                'unit_price' => Money::plain($item->unit_price_cents),
            ])->all()),
            'discount' => $record->discount_cents === 0 ? '' : Money::plain($record->discount_cents),
            'valid_until' => $record->valid_until->toDateString(),
            'notes' => (string) $record->notes,
        ]);
    }

    public function update(SaveQuoteRequest $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        $record = $this->findQuote($context, $quote);
        $this->authorize('manage', $record->serviceRequest);

        $quotes->update($record, $request->quoteData(), $this->actor($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Proposta nº '.$record->number.' atualizada.']);

        return to_route('tenant.requests.show', ['serviceRequest' => $record->service_request_id]);
    }

    public function send(Request $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        return $this->act($request, $context, $quote, fn (Quote $record) => $quotes->send($record, $this->actor($request)), 'Proposta enviada. O cliente recebe o link por e-mail quando tem e-mail cadastrado; você também pode mandar pelo WhatsApp.');
    }

    public function approve(Request $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        return $this->act($request, $context, $quote, fn (Quote $record) => $quotes->approve($record, $this->actor($request)), 'Aprovação do cliente registrada.');
    }

    public function reject(Request $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act($request, $context, $quote, fn (Quote $record) => $quotes->reject($record, $reason, $this->actor($request)), 'Recusa do cliente registrada.');
    }

    public function cancel(Request $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        return $this->act($request, $context, $quote, fn (Quote $record) => $quotes->cancel($record, $this->actor($request)), 'Proposta cancelada.');
    }

    public function revise(Request $request, TenantContext $context, QuoteService $quotes, int $quote): RedirectResponse
    {
        $record = $this->findQuote($context, $quote);
        $this->authorize('manage', $record->serviceRequest);

        $copy = $quotes->revise($record, $this->actor($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Nova versão criada como proposta nº '.$copy->number.'.']);

        return to_route('tenant.quotes.edit', ['quote' => $copy->getKey()]);
    }

    /**
     * @param  array{items: list<array{service_id: string, description: string, quantity: string, unit_price: string}>, discount: string, valid_until: string, notes: string}  $form
     */
    private function editor(TenantContext $context, ServiceRequest $record, ?Quote $quote, array $form): Response
    {
        $record->loadMissing('customer:id,name');

        return Inertia::render('tenant/quotes/form', [
            'request' => [
                'id' => $record->getKey(),
                'customer' => $record->customer?->name,
                'description' => str($record->description)->limit(240)->value(),
            ],
            'quote' => $quote === null ? null : ['id' => $quote->getKey(), 'number' => $quote->number],
            'form' => $form,
            'services' => Service::query()->forTenant($context->requireTenant())->where('active', true)->orderBy('name')->get()
                ->map(fn (Service $service): array => [
                    'id' => $service->id,
                    'name' => $service->name,
                    'price' => $service->price !== null && $service->price_type !== PriceType::OnRequest ? Money::plain((int) round(((float) $service->price) * 100)) : null,
                ])->values()->all(),
        ]);
    }

    /**
     * @param  \Closure(Quote): mixed  $action
     */
    private function act(Request $request, TenantContext $context, int $quote, \Closure $action, string $message): RedirectResponse
    {
        $record = $this->findQuote($context, $quote);
        $this->authorize('manage', $record->serviceRequest);

        $action($record);
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('tenant.requests.show', ['serviceRequest' => $record->service_request_id]);
    }

    private function findRequest(TenantContext $context, int $serviceRequestId): ServiceRequest
    {
        return ServiceRequest::query()->forTenant($context->requireTenant())->whereKey($serviceRequestId)->firstOrFail();
    }

    private function findQuote(TenantContext $context, int $quoteId): Quote
    {
        return Quote::query()->forTenant($context->requireTenant())->with(['items', 'serviceRequest'])->whereKey($quoteId)->firstOrFail();
    }
}
