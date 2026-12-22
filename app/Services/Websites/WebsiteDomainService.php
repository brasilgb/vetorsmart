<?php

namespace App\Services\Websites;

use App\Enums\DomainKind;
use App\Enums\DomainStatus;
use App\Enums\GrowthEventType;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GrowthEventRecorder;
use App\Services\OperationalNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manages the optional custom domains of a company. Every site has a standard address, /{segment}/{company} on the
 * platform domain, and a platform subdomain managed by TenantSubdomainService; a verified custom domain also serves the
 * site and becomes its canonical address. Custom domains stay pending until the DNS record is seen. A company can never
 * claim a name inside the platform's own namespace here.
 */
class WebsiteDomainService
{
    /**
     * Hours a custom domain may stay unverified before another company can register it. A pending name is only a claim;
     * it never keeps the real owner of the domain out for good.
     */
    public const int PENDING_CLAIM_HOURS = 72;

    /**
     * Daily checks in a row without the TXT record before a verified domain stops serving the site.
     */
    public const int MAX_CHECK_FAILURES = 3;

    public function __construct(
        private HostnameNormalizer $normalizer,
        private DomainVerifier $verifier,
        private TrustedHosts $trusted,
        private AuditLogger $auditLogger,
        private GrowthEventRecorder $growth,
        private OperationalNotifier $notifier,
    ) {}

    /**
     * Register a custom domain as pending and return it with the TXT value to publish.
     */
    public function addCustomDomain(Tenant $tenant, string $rawHostname, User $actor): TenantDomain
    {
        $hostname = $this->normalizer->normalize($rawHostname);

        if ($hostname === null) {
            throw ValidationException::withMessages(['hostname' => 'Informe um domínio válido, como www.suaempresa.com.br.']);
        }

        if ($this->isPlatformName($hostname) || ! $this->isAvailable($hostname, $tenant)) {
            throw ValidationException::withMessages(['hostname' => 'Este domínio não está disponível.']);
        }

        $this->ensureLimit($tenant);

        return DB::transaction(function () use ($tenant, $hostname, $actor): TenantDomain {
            $domain = TenantDomain::create([
                'tenant_id' => $tenant->getKey(),
                'hostname' => $hostname,
                'kind' => DomainKind::Custom,
                'status' => DomainStatus::Pending,
                'verification_token' => Str::random(32),
                'is_primary' => false,
            ]);

            $this->auditLogger->record('website.domain_added', $tenant, $domain, ['kind' => 'custom'], $actor);

            return $domain;
        });
    }

    /**
     * Check the DNS record. Returns true when the domain became verified now.
     */
    public function verify(TenantDomain $domain, User $actor): bool
    {
        if ($domain->status === DomainStatus::Verified) {
            return true;
        }

        $expected = $this->expectedRecord($domain);

        if (! $this->verifier->hasVerificationRecord($domain->hostname, $expected)) {
            return false;
        }

        $domain->forceFill(['status' => DomainStatus::Verified, 'verified_at' => now(), 'last_checked_at' => now(), 'check_failures' => 0])->save();
        $this->trusted->forgetCache();

        $tenant = $domain->tenant;
        $this->growth->record($tenant, GrowthEventType::DomainVerified, $domain);
        $this->auditLogger->record('website.domain_verified', $tenant, $domain, [], $actor);

        return true;
    }

    /**
     * Check a verified custom domain again. The TXT record must stay published: after MAX_CHECK_FAILURES daily checks
     * in a row without it, the domain stops serving the site (the standard address keeps working) and the owners are
     * told. A single DNS hiccup never takes a site down. Returns whether the domain is still serving.
     */
    public function recheck(TenantDomain $domain): bool
    {
        if ($domain->kind !== DomainKind::Custom || $domain->status !== DomainStatus::Verified) {
            return $domain->isServing();
        }

        if ($this->verifier->hasVerificationRecord($domain->hostname, $this->expectedRecord($domain))) {
            $domain->forceFill(['last_checked_at' => now(), 'check_failures' => 0])->save();

            return true;
        }

        $failures = $domain->check_failures + 1;

        if ($failures < self::MAX_CHECK_FAILURES) {
            $domain->forceFill(['last_checked_at' => now(), 'check_failures' => $failures])->save();

            return true;
        }

        $domain->forceFill(['status' => DomainStatus::Failed, 'is_primary' => false, 'last_checked_at' => now(), 'check_failures' => $failures])->save();
        $this->trusted->forgetCache();

        $this->auditLogger->record('website.domain_lost', $domain->tenant, $domain, ['failures' => $failures], null);
        $this->notifier->domainLost($domain);

        return false;
    }

    /**
     * Make a verified domain the one visitors are redirected to. Only one per company.
     */
    public function makePrimary(TenantDomain $domain, User $actor): void
    {
        if ($domain->kind !== DomainKind::Custom) {
            throw ValidationException::withMessages(['domain' => 'Somente um domínio próprio pode ser o principal.']);
        }

        if (! $domain->isServing()) {
            throw ValidationException::withMessages(['domain' => 'Somente um domínio verificado pode ser o principal.']);
        }

        DB::transaction(function () use ($domain, $actor): void {
            TenantDomain::query()->forTenant($domain->tenant_id)->where('kind', DomainKind::Custom)->where('is_primary', true)->update(['is_primary' => false]);
            $domain->forceFill(['is_primary' => true])->save();

            $this->auditLogger->record('website.domain_primary', $domain->tenant, $domain, [], $actor);
        });
    }

    /**
     * Remove a custom domain. Platform subdomains are never removed: the current one is the company's address and the
     * earlier ones keep redirecting and stay reserved for the company (see TenantSubdomainService).
     */
    public function remove(TenantDomain $domain, User $actor): void
    {
        if ($domain->kind !== DomainKind::Custom) {
            throw ValidationException::withMessages(['domain' => 'O endereço VetorSmart da empresa não pode ser removido. Você pode alterá-lo em Meu Site → Domínios.']);
        }

        $tenant = $domain->tenant;
        $hostname = $domain->hostname;

        $domain->delete();
        $this->trusted->forgetCache();

        $this->auditLogger->record('website.domain_removed', $tenant, null, ['hostname_kind' => str_contains($hostname, (string) config('platform.tenant_base_domain')) ? 'subdomain' : 'custom'], $actor);
    }

    public function expectedRecord(TenantDomain $domain): string
    {
        return 'vetorsmart-verify='.$domain->verification_token;
    }

    private function ensureLimit(Tenant $tenant): void
    {
        // Platform subdomains are created by the platform and do not count against the company's custom domains.
        $count = TenantDomain::query()->forTenant($tenant)->where('kind', DomainKind::Custom)->count();

        if ($count >= (int) config('platform.max_domains_per_tenant')) {
            throw ValidationException::withMessages(['hostname' => 'Limite de domínios atingido para esta empresa.']);
        }
    }

    /**
     * A hostname is free when nobody holds it, or when another company left it unverified for more than
     * PENDING_CLAIM_HOURS: that stale claim is released (and recorded) so the real owner can register it.
     */
    private function isAvailable(string $hostname, Tenant $tenant): bool
    {
        $existing = TenantDomain::query()->where('hostname', $hostname)->first();

        if ($existing === null) {
            return true;
        }

        $stale = $existing->kind === DomainKind::Custom
            && $existing->status !== DomainStatus::Verified
            && $existing->tenant_id !== $tenant->getKey()
            && $existing->updated_at !== null
            && $existing->updated_at->lte(now()->subHours(self::PENDING_CLAIM_HOURS));

        if (! $stale) {
            return false;
        }

        $this->auditLogger->record('website.domain_claim_released', $existing->tenant, null, ['reason' => 'unverified', 'hours' => self::PENDING_CLAIM_HOURS], null);
        $existing->delete();

        return true;
    }

    /**
     * Names inside the platform's own namespace cannot be claimed by a company.
     */
    private function isPlatformName(string $hostname): bool
    {
        $central = (string) config('platform.central_host');
        $base = (string) config('platform.tenant_base_domain');

        if ($hostname === $central || $hostname === $base || str_ends_with($hostname, '.'.$base)) {
            return true;
        }

        return false;
    }
}
