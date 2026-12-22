<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\CustomerStatus;
use App\Enums\MembershipStatus;
use App\Enums\QuoteStatus;
use App\Enums\RequestOrigin;
use App\Enums\RequestStatus;
use App\Enums\TenantRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Operations\AssignServiceRequestRequest;
use App\Http\Requests\Tenant\Operations\RealizedAmountRequest;
use App\Http\Requests\Tenant\Operations\ReasonRequest;
use App\Http\Requests\Tenant\Operations\ScheduleAppointmentRequest;
use App\Http\Requests\Tenant\Operations\StoreServiceRequestRequest;
use App\Http\Requests\Tenant\Operations\TriageServiceRequestRequest;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\FieldCheck;
use App\Models\Professional;
use App\Models\Quote;
use App\Models\Service;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\AppointmentScheduler;
use App\Services\Operations\AppointmentLink;
use App\Services\Operations\QuoteLink;
use App\Services\ServiceRequestService;
use App\Services\Tenancy\TenantContext;
use App\Support\Money;
use App\Support\WhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ServiceRequestController extends Controller
{
    /**
     * Customers offered at once in the new request form. A larger list is reached by searching.
     */
    private const int CUSTOMER_OPTIONS = 50;

    /**
     * Status filter for requests closed without the service (cancelled or not performed).
     */
    private const string CLOSED_WITHOUT_SERVICE = 'sem-servico';

    public function index(Request $request, TenantContext $context): Response
    {
        $this->authorize('viewAny', ServiceRequest::class);

        $query = ServiceRequest::query()
            ->forTenant($context->requireTenant())
            ->with(['customer:id,name', 'service:id,name', 'tenant:id,timezone', 'assignee:id,name'])
            ->latest('id');

        $status = $request->string('status')->value();

        match (true) {
            RequestStatus::tryFrom($status) !== null => $query->where('status', $status),
            // Closed without the service: cancelled or not performed (Meu Crescimento counts them together).
            $status === self::CLOSED_WITHOUT_SERVICE => $query->whereIn('status', [RequestStatus::Cancelled->value, RequestStatus::NotPerformed->value]),
            default => $status = '',
        };

        // Completed services whose amount was not informed, and open requests without recent movement.
        $withoutAmount = $request->boolean('sem_valor');

        if ($withoutAmount) {
            $query->where('status', RequestStatus::Completed->value)->whereNull('realized_amount_cents');
        }

        $stalled = $request->boolean('parada');

        if ($stalled) {
            $query->stalled();
        }

        $origin = $request->string('origem')->value();

        if (RequestOrigin::tryFrom($origin) !== null) {
            $query->where('origin', $origin);
        }

        $tenant = $context->requireTenant();
        $assignees = $this->assignees($tenant->id);
        $responsible = $request->string('responsavel')->value();

        match (true) {
            $responsible === 'nenhum' => $query->whereNull('assigned_user_id'),
            $responsible === 'meus' => $query->where('assigned_user_id', $request->user()?->getKey()),
            ctype_digit($responsible) && collect($assignees)->contains('id', (int) $responsible) => $query->where('assigned_user_id', (int) $responsible),
            default => $responsible = '',
        };

        // Period in the company's own calendar: of arrival (default) or of closing ("data=encerramento").
        $from = $this->localDate($request->string('de')->value());
        $until = $this->localDate($request->string('ate')->value());
        $dateField = $request->string('data')->value() === 'encerramento' ? 'encerramento' : 'recebimento';
        $column = $dateField === 'encerramento' ? 'closed_at' : 'created_at';

        if ($from !== null) {
            $query->where($column, '>=', $tenant->startOfLocalDay($from)->utc());
        }

        if ($until !== null) {
            $query->where($column, '<', $tenant->startOfLocalDay($until)->addDay()->utc());
        }

        return Inertia::render('tenant/requests/index', [
            'filters' => [
                'status' => $status,
                'origem' => RequestOrigin::tryFrom($origin) !== null ? $origin : '',
                'responsavel' => $responsible,
                'de' => $from ?? '',
                'ate' => $until ?? '',
                'data' => $dateField === 'encerramento' ? 'encerramento' : '',
                'sem_valor' => $withoutAmount ? '1' : '',
                'parada' => $stalled ? '1' : '',
            ],
            'assignees' => $assignees,
            'statuses' => $this->statusOptions(),
            'origins' => array_map(fn (RequestOrigin $item): array => ['value' => $item->value, 'label' => $item->label()], RequestOrigin::cases()),
            'requests' => $query->paginate(15)->withQueryString()->through(fn (ServiceRequest $serviceRequest): array => $this->row($serviceRequest)),
        ]);
    }

    /**
     * The customer list is searched on the server and capped, so the page stays small for a company with many
     * customers. The search reloads only the customer props.
     */
    public function create(Request $request, TenantContext $context): Response
    {
        $this->authorize('create', ServiceRequest::class);

        $tenant = $context->requireTenant();
        $term = $request->string('q')->trim()->limit(100, '')->value();

        $query = Customer::query()->forTenant($tenant)->where('status', CustomerStatus::Active->value)->orderBy('name')->orderBy('id');

        if ($term !== '') {
            $query->search($term);
        }

        $customers = $query->limit(self::CUSTOMER_OPTIONS + 1)->get(['id', 'name']);

        return Inertia::render('tenant/requests/create', [
            'filters' => ['q' => $term],
            'customers' => $customers->take(self::CUSTOMER_OPTIONS)->map(fn (Customer $customer): array => ['id' => $customer->id, 'name' => $customer->name])->values()->all(),
            'hasMoreCustomers' => $customers->count() > self::CUSTOMER_OPTIONS,
            'hasCustomers' => $term === '' ? $customers->isNotEmpty() : Customer::query()->forTenant($tenant)->where('status', CustomerStatus::Active->value)->exists(),
        ]);
    }

    public function store(StoreServiceRequestRequest $request, TenantContext $context, ServiceRequestService $requests): RedirectResponse
    {
        $this->authorize('create', ServiceRequest::class);

        $serviceRequest = $requests->create($context->requireTenant(), $request->validated(), $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Solicitação registrada.']);

        return to_route('tenant.requests.show', ['serviceRequest' => $serviceRequest->getKey()]);
    }

    public function show(TenantContext $context, int $serviceRequest, AppointmentLink $links, QuoteLink $quoteLinks, AppointmentScheduler $scheduler): Response
    {
        $record = $this->findRequest($context, $serviceRequest);

        $this->authorize('view', $record);

        $record->load(['assignee:id,name', 'customer:id,name,phone,whatsapp', 'service:id,name,duration_minutes,requires_evaluation', 'professional:id,name', 'events.user:id,name', 'appointments.professional:id,name', 'appointments.fieldChecks', 'quotes', 'municipality', ...ServiceRequest::attendanceRelations($record->tenant_id)]);

        $tenant = $context->requireTenant();

        return Inertia::render('tenant/requests/show', [
            'request' => [
                ...$this->row($record),
                'description' => $record->description,
                'origin' => $record->origin->label(),
                'origin_value' => $record->origin->value,
                ...$record->traceability(),
                // Municipality the visitor confirmed in the request form (IBGE registry), when known.
                'municipality' => $record->municipality?->label(),
                'closing_reason' => $record->closing_reason,
                'customer_phone' => $record->customer->whatsapp ?? $record->customer->phone,
                'service_id' => $record->service_id,
                'priority_value' => $record->priority->value,
                'duration_minutes' => $record->service?->duration_minutes,
                'professional_id' => $record->professional_id,
                'open' => $record->status->isOpen(),
                'can_triage' => in_array($record->status, [RequestStatus::Requested, RequestStatus::Triaged], true),
                'can_schedule' => $record->status === RequestStatus::Triaged && $record->service_id !== null,
                'can_start' => $record->status === RequestStatus::Scheduled && ! $record->appointments->contains(fn (Appointment $appointment): bool => $appointment->isVisit() && $appointment->status->isActive()),
                'can_complete' => $record->status === RequestStatus::InProgress,
                'can_close_unperformed' => in_array($record->status, [RequestStatus::Scheduled, RequestStatus::InProgress], true),
                'can_cancel' => $record->status->isOpen(),
                'assigned_user_id' => $record->assigned_user_id,
                'can_assign' => $record->status->isOpen() && Gate::allows('assign', $record),
                'realized_amount' => $record->realized_amount_cents === null ? null : Money::format($record->realized_amount_cents),
                'realized_amount_input' => $record->realized_amount_cents === null ? '' : Money::plain($record->realized_amount_cents),
                'realized_amount_recorded_at' => $record->realized_amount_recorded_at === null ? null : $tenant->toLocal($record->realized_amount_recorded_at)->format('d/m/Y H:i'),
                'can_record_amount' => $record->status === RequestStatus::Completed && Gate::allows('recordAmount', $record),
            ],
            'events' => $record->events->map(fn ($event): array => [
                'id' => $event->id,
                'type' => $event->type,
                'to_status' => $event->to_status ? RequestStatus::from($event->to_status)->label() : null,
                'note' => $event->note,
                'user' => $event->user?->name,
                'at' => $tenant->toLocal($event->created_at)->format('d/m/Y H:i'),
            ])->values()->all(),
            'appointments' => $record->appointments->map(function (Appointment $appointment) use ($tenant, $record, $links): array {
                $when = $tenant->toLocal($appointment->starts_at)->format('d/m/Y H:i');
                // The customer's link exists only while the customer can still answer: active and not started.
                $open = $appointment->status->isActive() && $appointment->starts_at->isFuture();

                return [
                    'id' => $appointment->id,
                    'starts_at' => $when,
                    'date' => $tenant->toLocal($appointment->starts_at)->format('Y-m-d'),
                    'professional' => $appointment->professional?->name,
                    'status' => $appointment->status->label(),
                    'kind' => $appointment->kind->value,
                    'kind_label' => $appointment->kind->label(),
                    'visit_findings' => $appointment->visit_findings,
                    'field_checks' => $appointment->fieldChecks->map(fn (FieldCheck $check): array => [
                        'id' => $check->id,
                        'label' => $check->type->label(),
                        'at' => $tenant->toLocal($check->occurred_at)->format('d/m/Y H:i'),
                        'outcome' => $check->outcome?->label(),
                        'note' => $check->note,
                        'conflict' => $check->conflict,
                        'map_url' => $check->mapUrl(),
                    ])->values()->all(),
                    'can_complete_visit' => $appointment->isVisit() && $appointment->status->isActive() && $record->status === RequestStatus::Scheduled,
                    'confirmation' => $appointment->customerConfirmation($tenant->confirmationPolicy()),
                    'can_team_confirm' => $appointment->awaitsTeam(),
                    'customer_link' => $open ? $links->show($appointment) : null,
                    'whatsapp_url' => $open ? $links->whatsapp($appointment, $record->customer->whatsapp ?? $record->customer->phone, $tenant->settings?->business_name ?: $tenant->name, $record->service->name ?? 'atendimento', $when) : null,
                ];
            })->values()->all(),
            'quotes' => $record->quotes->map(function (Quote $quote) use ($tenant, $record, $quoteLinks): array {
                $quote->setRelation('tenant', $tenant);
                $awaits = $quote->awaitsCustomer();
                $total = Money::format($quote->total_cents);

                return [
                    'id' => $quote->id,
                    'number' => $quote->number,
                    'status' => $quote->presentedStatus(),
                    'total' => $total,
                    'valid_until' => $quote->valid_until->format('d/m/Y'),
                    'sent_at' => $quote->sent_at === null ? null : $tenant->toLocal($quote->sent_at)->format('d/m/Y H:i'),
                    'decided_at' => $quote->decided_at === null ? null : $tenant->toLocal($quote->decided_at)->format('d/m/Y H:i'),
                    'decision_reason' => $quote->decision_reason,
                    'customer_link' => $quote->sent_at !== null && $quote->status !== QuoteStatus::Draft ? $quoteLinks->show($quote) : null,
                    'whatsapp_url' => $awaits ? $quoteLinks->whatsapp($quote, $record->customer->whatsapp ?? $record->customer->phone, $tenant->settings?->business_name ?: $tenant->name, $total) : null,
                    'can_edit' => $quote->status === QuoteStatus::Draft,
                    'can_send' => $quote->status === QuoteStatus::Draft && $record->status->isOpen(),
                    'can_record_answer' => $awaits,
                    'can_cancel' => in_array($quote->status, [QuoteStatus::Draft, QuoteStatus::Sent], true),
                    'can_revise' => $quote->status !== QuoteStatus::Draft && $record->status->isOpen(),
                ];
            })->values()->all(),
            'can_create_quote' => $record->status->isOpen(),
            'review_whatsapp_url' => $this->reviewWhatsApp($record, $tenant),
            'suggested_kind' => $scheduler->suggestedKind($record, $record->service)->value,
            'requires_evaluation' => (bool) $record->service?->requires_evaluation,
            'assignees' => $this->assignees($record->tenant_id),
            'services' => Service::query()->forTenant($record->tenant_id)->where('active', true)->orderBy('name')->get(['id', 'name', 'duration_minutes'])->all(),
            'professionals' => Professional::query()->forTenant($record->tenant_id)->where('active', true)->orderBy('name')
                ->with('services:id')->get(['id', 'name'])
                ->map(fn (Professional $professional): array => [
                    'id' => $professional->id,
                    'name' => $professional->name,
                    'service_ids' => $professional->services->pluck('id')->all(),
                ])->values()->all(),
        ]);
    }

    public function triage(TriageServiceRequestRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);

        $this->authorize('manage', $record);

        $requests->triage($record, $request->validated(), $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Triagem registrada.']);

        return back();
    }

    public function schedule(ScheduleAppointmentRequest $request, TenantContext $context, AppointmentScheduler $scheduler, int $serviceRequest): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);

        $this->authorize('manage', $record);

        $professional = Professional::query()->forTenant($record->tenant_id)->whereKey($request->integer('professional_id'))->firstOrFail();

        $appointment = $scheduler->schedule($record, $professional, $request->startsAt($context->requireTenant()), $this->actor($request), $request->kind());

        Inertia::flash('toast', ['type' => 'success', 'message' => $appointment->isVisit() ? 'Visita técnica agendada.' : 'Atendimento agendado.']);

        return back();
    }

    /**
     * The team confirms a booking made by the customer that was waiting for it.
     */
    public function confirmAppointment(Request $request, TenantContext $context, AppointmentScheduler $scheduler, int $serviceRequest, int $appointment): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('manage', $record);

        $booking = Appointment::query()->forTenant($record->tenant_id)->where('service_request_id', $record->getKey())->whereKey($appointment)->firstOrFail();
        $scheduler->confirmByTeam($booking, $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Horário confirmado. O cliente recebe a confirmação por e-mail.']);

        return back();
    }

    /**
     * The team refuses a booking made by the customer: the time is freed and the request goes back to triage.
     */
    public function refuseAppointment(Request $request, TenantContext $context, AppointmentScheduler $scheduler, int $serviceRequest, int $appointment): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('manage', $record);

        $booking = Appointment::query()->forTenant($record->tenant_id)->where('service_request_id', $record->getKey())->whereKey($appointment)->firstOrFail();

        if (! $booking->awaitsTeam()) {
            throw ValidationException::withMessages(['appointment' => 'Este horário não está aguardando confirmação.']);
        }

        $scheduler->cancel($booking, 'Horário não confirmado pela empresa.', $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Horário recusado e liberado. Combine outro horário com o cliente.']);

        return back();
    }

    /**
     * Record what the technical visit found; the request goes back to triage, ready for the quote.
     */
    public function completeVisit(Request $request, TenantContext $context, AppointmentScheduler $scheduler, int $serviceRequest, int $appointment): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('manage', $record);

        $findings = $request->validate(
            ['findings' => ['required', 'string', 'min:5', 'max:2000']],
            ['findings.required' => 'Descreva o que foi visto na visita.', 'findings.min' => 'Descreva o que foi visto na visita.'],
        )['findings'];

        $visit = Appointment::query()->forTenant($record->tenant_id)->where('service_request_id', $record->getKey())->whereKey($appointment)->firstOrFail();
        $scheduler->completeVisit($visit, trim($findings), $this->actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Visita registrada. Monte a proposta com base no que foi visto.']);

        return back();
    }

    public function start(Request $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        return $this->transition($request, $context, $serviceRequest, fn (ServiceRequest $record) => $requests->start($record, $this->actor($request)), 'Atendimento iniciado.');
    }

    public function complete(RealizedAmountRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        return $this->transition($request, $context, $serviceRequest, fn (ServiceRequest $record) => $requests->complete($record, $this->actor($request), $request->cents()), 'Atendimento concluído.');
    }

    /**
     * Choose or change the member responsible for the request (owners and admins).
     */
    public function assign(AssignServiceRequestRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('assign', $record);

        $userId = $request->validated('assigned_user_id');
        $assignee = $userId === null ? null : User::query()->find((int) $userId);

        if ($userId !== null && $assignee === null) {
            throw ValidationException::withMessages(['assigned_user_id' => ['Escolha uma pessoa ativa da equipe desta empresa.']]);
        }

        $requests->assign($record, $assignee, $this->actor($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => $assignee === null ? 'Solicitação sem responsável.' : 'Responsável definido: '.$assignee->name.'.']);

        return back();
    }

    /**
     * Record or correct the realized amount of a completed service.
     */
    public function amount(RealizedAmountRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);
        $this->authorize('recordAmount', $record);

        $requests->recordRealizedAmount($record, $request->cents(), $this->actor($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => $request->cents() === null ? 'Valor realizado marcado como não informado.' : 'Valor realizado registrado.']);

        return back();
    }

    public function notPerformed(ReasonRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        return $this->transition($request, $context, $serviceRequest, fn (ServiceRequest $record) => $requests->markNotPerformed($record, $request->string('reason')->value(), $this->actor($request)), 'Atendimento registrado como não realizado.');
    }

    public function cancel(ReasonRequest $request, TenantContext $context, ServiceRequestService $requests, int $serviceRequest): RedirectResponse
    {
        return $this->transition($request, $context, $serviceRequest, fn (ServiceRequest $record) => $requests->cancel($record, $request->string('reason')->value(), $this->actor($request)), 'Solicitação cancelada.');
    }

    /**
     * @param  \Closure(ServiceRequest): mixed  $action
     */
    private function transition(Request $request, TenantContext $context, int $serviceRequest, \Closure $action, string $message): RedirectResponse
    {
        $record = $this->findRequest($context, $serviceRequest);

        $this->authorize('manage', $record);

        $action($record);

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ServiceRequest $serviceRequest): array
    {
        return [
            'id' => $serviceRequest->id,
            'customer' => $serviceRequest->customer?->name,
            'customer_id' => $serviceRequest->customer_id,
            'service' => $serviceRequest->service?->name,
            'priority' => $serviceRequest->priority->label(),
            'origin' => $serviceRequest->origin->value,
            'origin_label' => $serviceRequest->origin->label(),
            'discovery' => $serviceRequest->discovery?->label(),
            'assignee' => $serviceRequest->assignee?->name,
            'status' => $serviceRequest->status->value,
            'status_label' => $serviceRequest->status->label(),
            'created_at' => $serviceRequest->tenant->toLocal($serviceRequest->created_at)->format('d/m/Y H:i'),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return [
            ...array_map(
                fn (RequestStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
                RequestStatus::cases(),
            ),
            ['value' => self::CLOSED_WITHOUT_SERVICE, 'label' => 'Canceladas ou não realizadas'],
        ];
    }

    /**
     * Active members of the company who can be responsible for a request.
     *
     * @return list<array{id: int, name: string}>
     */
    private function assignees(int $tenantId): array
    {
        return array_values(TenantUser::query()
            ->forTenant($tenantId)
            ->where('status', MembershipStatus::Active->value)
            ->where('role', '!=', TenantRole::Field->value)
            ->whereHas('user', fn ($query) => $query->where('status', UserStatus::Active->value))
            ->with('user:id,name')
            ->get()
            ->map(fn (TenantUser $member): array => ['id' => (int) $member->user_id, 'name' => (string) $member->user?->name])
            ->sortBy('name')
            ->values()
            ->all());
    }

    /**
     * A date typed in a filter (Y-m-d), or null when it is not one.
     */
    private function localDate(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)) ? $value : null;
    }

    private function findRequest(TenantContext $context, int $serviceRequestId): ServiceRequest
    {
        return ServiceRequest::query()->forTenant($context->requireTenant())->whereKey($serviceRequestId)->firstOrFail();
    }

    /**
     * The WhatsApp message asking a customer of a completed service for a Google review, when the company set its link.
     */
    private function reviewWhatsApp(ServiceRequest $record, Tenant $tenant): ?string
    {
        $reviewUrl = $tenant->settings?->googleReviewUrl();

        if ($record->status !== RequestStatus::Completed || $reviewUrl === null || $record->customer === null) {
            return null;
        }

        $business = $tenant->settings->business_name ?: $tenant->name;
        $first = str($record->customer->name)->before(' ')->value();

        return WhatsApp::url($record->customer->whatsapp ?? $record->customer->phone, "Olá, {$first}! Aqui é da {$business}. Obrigado por confiar no nosso trabalho. Se puder, deixe sua avaliação no Google, leva um minuto e nos ajuda muito: {$reviewUrl}");
    }
}
