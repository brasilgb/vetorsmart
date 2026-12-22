<?php

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ServiceRequest;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Operations\AppointmentLink;
use App\Services\Websites\WebsiteService;

test('the company color is used on the pages its customers open, kept readable on white', function () {
    $tenant = Tenant::factory()->create();
    $setting = TenantSetting::factory()->create(['tenant_id' => $tenant->id, 'brand_color' => '#1E3A5F']);
    $request = ServiceRequest::factory()->create(['tenant_id' => $tenant->id, 'customer_id' => Customer::factory()->create(['tenant_id' => $tenant->id])->id]);
    $appointment = Appointment::factory()->create([
        'tenant_id' => $tenant->id,
        'service_request_id' => $request->id,
        'professional_id' => Professional::factory()->create(['tenant_id' => $tenant->id])->id,
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $path = str(app(AppointmentLink::class)->show($appointment))->after((string) config('platform.public_url'))->value();

    $this->get($path)->assertOk()->assertSee('--accent: #1E3A5F', false);

    // Cyan does not reach 4.5:1 on white, so the page uses a darker shade of it.
    $setting->forceFill(['brand_color' => '#06B6D4'])->save();

    $this->get($path)->assertOk()->assertDontSee('--accent: #06B6D4', false)->assertSee('--accent: '.$setting->refresh()->brandAccent(), false);
});

test('a new site starts in the company color', function () {
    $tenant = Tenant::factory()->create();
    TenantSetting::factory()->create(['tenant_id' => $tenant->id, 'brand_color' => '#1E3A5F']);

    expect(app(WebsiteService::class)->ensure($tenant)->draft_content['accent_color'])->toBe('#1E3A5F');
});
