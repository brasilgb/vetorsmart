<?php

use App\Enums\DomainKind;
use App\Enums\DomainStatus;
use App\Enums\NotificationCategory;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantNotification;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Websites\DomainVerifier;
use App\Services\Websites\WebsiteDomainService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * DNS double whose TXT record can be removed during the test.
 */
function switchableVerifier(bool $present): object
{
    $verifier = new class($present) implements DomainVerifier
    {
        public function __construct(public bool $present) {}

        public function hasVerificationRecord(string $hostname, string $expectedValue): bool
        {
            return $this->present;
        }
    };

    app()->instance(DomainVerifier::class, $verifier);

    return $verifier;
}

function domainCompany(string $name): array
{
    $tenant = Tenant::factory()->create(['name' => $name]);
    TenantSetting::factory()->create(['tenant_id' => $tenant->id]);
    $owner = User::factory()->create();
    TenantUser::factory()->owner()->create(['tenant_id' => $tenant->id, 'user_id' => $owner->id]);

    return ['tenant' => $tenant, 'owner' => $owner];
}

beforeEach(function () {
    Notification::fake();
});

test('an unverified claim on a domain blocks other companies only for three days', function () {
    switchableVerifier(false);
    $squatter = domainCompany('Primeira');
    $owner = domainCompany('Dona do domínio');
    $domains = app(WebsiteDomainService::class);

    $claim = $domains->addCustomDomain($squatter['tenant'], 'www.climatotal.com.br', $squatter['owner']);

    expect(fn () => $domains->addCustomDomain($owner['tenant'], 'www.climatotal.com.br', $owner['owner']))->toThrow(ValidationException::class);

    $this->travel(WebsiteDomainService::PENDING_CLAIM_HOURS + 1)->hours();

    expect(fn () => $domains->addCustomDomain($squatter['tenant'], 'www.climatotal.com.br', $squatter['owner']))->toThrow(ValidationException::class);

    $domain = $domains->addCustomDomain($owner['tenant'], 'www.climatotal.com.br', $owner['owner']);

    expect($domain->tenant_id)->toBe($owner['tenant']->id)
        ->and(TenantDomain::query()->find($claim->id))->toBeNull();
});

test('a verified domain is never released, however old', function () {
    switchableVerifier(true);
    $first = domainCompany('Primeira');
    $other = domainCompany('Outra');
    $domains = app(WebsiteDomainService::class);

    $domain = $domains->addCustomDomain($first['tenant'], 'www.climatotal.com.br', $first['owner']);
    $domains->verify($domain, $first['owner']);
    $this->travel(30)->days();

    expect(fn () => $domains->addCustomDomain($other['tenant'], 'www.climatotal.com.br', $other['owner']))->toThrow(ValidationException::class);
});

test('the daily recheck stops serving a domain only after three checks in a row without the record, and tells the owners', function () {
    $verifier = switchableVerifier(true);
    $company = domainCompany('Clima Total');
    $domains = app(WebsiteDomainService::class);
    $domain = $domains->addCustomDomain($company['tenant'], 'www.climatotal.com.br', $company['owner']);
    $domains->verify($domain, $company['owner']);
    $domains->makePrimary($domain->refresh(), $company['owner']);

    $verifier->present = false;

    foreach ([1, 2] as $day) {
        $this->travel(1)->days();
        $this->artisan('domains:recheck')->assertSuccessful();
        expect($domain->refresh()->status)->toBe(DomainStatus::Verified)->and($domain->check_failures)->toBe($day);
    }

    // The record came back: the count starts again.
    $verifier->present = true;
    $this->travel(1)->days();
    $this->artisan('domains:recheck');
    expect($domain->refresh()->check_failures)->toBe(0);

    $verifier->present = false;

    foreach ([1, 2, 3] as $day) {
        $this->travel(1)->days();
        $this->artisan('domains:recheck');
    }

    $domain->refresh();
    $notice = TenantNotification::query()->forTenant($company['tenant'])->where('category', NotificationCategory::AdminNotice)->sole();

    expect($domain->status)->toBe(DomainStatus::Failed)
        ->and($domain->is_primary)->toBeFalse()
        ->and($domain->kind)->toBe(DomainKind::Custom)
        ->and($notice->title)->toBe('O domínio www.climatotal.com.br deixou de exibir o seu site');

    // Publishing the record again and verifying brings it back.
    $verifier->present = true;
    expect($domains->verify($domain, $company['owner']))->toBeTrue()
        ->and($domain->refresh()->status)->toBe(DomainStatus::Verified)
        ->and($domain->check_failures)->toBe(0);
});

test('the recheck runs at most once a day per domain', function () {
    $verifier = switchableVerifier(true);
    $company = domainCompany('Clima Total');
    $domains = app(WebsiteDomainService::class);
    $domain = $domains->addCustomDomain($company['tenant'], 'www.climatotal.com.br', $company['owner']);
    $domains->verify($domain, $company['owner']);

    $verifier->present = false;
    $this->artisan('domains:recheck');
    $this->artisan('domains:recheck');
    $this->travel(21)->hours();
    $this->artisan('domains:recheck');

    expect($domain->refresh()->check_failures)->toBe(1);
});
