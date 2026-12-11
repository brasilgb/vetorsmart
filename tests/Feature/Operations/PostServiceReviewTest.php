<?php

use App\Enums\RequestStatus;
use App\Models\Customer;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\OperationalMail;
use App\Services\ServiceRequestService;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Notification::fake();

    $this->tenant = Tenant::factory()->create(['name' => 'Clima Total']);
    $this->setting = TenantSetting::factory()->create(['tenant_id' => $this->tenant->id, 'business_name' => 'Clima Total Ltda']);
    $this->owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id]);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Maria Souza', 'email' => 'maria@example.com', 'whatsapp' => '11988887777']);
    $this->request = ServiceRequest::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'status' => RequestStatus::InProgress]);
});

function withReviewLink(object $test): void
{
    $test->setting->forceFill(['settings' => [...($test->setting->settings ?? []), 'google_review_url' => 'https://g.page/r/clima-total/review']])->save();
}

test('the completion e-mail invites the customer to review the company on Google when the link is set', function () {
    withReviewLink($this);

    app(ServiceRequestService::class)->complete($this->request, $this->owner);

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail): bool => $mail->subjectLine === 'Atendimento concluído · Clima Total Ltda'
        && $mail->actionText === 'Avaliar no Google'
        && $mail->actionUrl === 'https://g.page/r/clima-total/review');

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('review_whatsapp_url', fn (string $url): bool => str_starts_with($url, 'https://wa.me/5511988887777?text=')
            && str_contains(urldecode($url), 'Olá, Maria! Aqui é da Clima Total Ltda.')
            && str_contains(urldecode($url), 'https://g.page/r/clima-total/review')));
});

test('without a review link the completion e-mail has no button and the panel offers no review request', function () {
    app(ServiceRequestService::class)->complete($this->request, $this->owner);

    Notification::assertSentOnDemand(OperationalMail::class, fn (OperationalMail $mail): bool => $mail->subjectLine === 'Atendimento concluído · Clima Total Ltda' && $mail->actionUrl === null);

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('review_whatsapp_url', null));
});

test('an open request never offers the review request', function () {
    withReviewLink($this);

    $this->actingAs($this->owner)->get("/solicitacoes/{$this->request->id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('review_whatsapp_url', null));
});
