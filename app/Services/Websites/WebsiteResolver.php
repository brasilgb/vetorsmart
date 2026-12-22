<?php

namespace App\Services\Websites;

use App\Enums\DomainStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\WebsiteStatus;
use App\Models\Segment;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantWebsite;
use App\Models\WebsiteVersion;
use App\Services\Billing\BillingEnforcement;
use Illuminate\Support\Facades\Cache;

/**
 * Identifies a public company site. The official address is /{segment}/{company} on the platform domain; a site
 * is live only when the company is active, its segment is active and its site is published. Anything else returns
 * null, which callers answer with a generic not-found. Published content is cached by version, which is immutable,
 * so a new publication naturally replaces the cached copy.
 */
class WebsiteResolver
{
    public function __construct(private HostnameNormalizer $normalizer, private ReservedPaths $reserved, private BillingEnforcement $enforcement) {}

    /**
     * The live site at /{segment}/{company}. Both slugs come from the URL only; nothing from the session or the payload.
     *
     * @return array{tenant: Tenant, website: TenantWebsite, content: array<string, mixed>}|null
     */
    public function resolvePath(string $segmentSlug, string $companySlug): ?array
    {
        if ($this->reserved->isReserved($segmentSlug)) {
            return null;
        }

        $segment = Segment::query()->where('slug', $segmentSlug)->where('active', true)->first();

        // Slugs are compared exactly: the database collation would otherwise accept other casings as the same address.
        if ($segment === null || $segment->slug !== $segmentSlug) {
            return null;
        }

        $tenant = Tenant::query()
            ->where('segment_id', $segment->id)
            ->where('slug', $companySlug)
            ->where('status', TenantStatus::Active)
            ->first();

        if ($tenant === null || $tenant->slug !== $companySlug) {
            return null;
        }

        $tenant->setRelation('segment', $segment);

        return $this->liveSite($tenant);
    }

    /**
     * The live site behind a verified hostname: a company's own domain, which serves the site, or an earlier platform
     * subdomain, which only redirects. A company's site is live under the same rules as at its standard address.
     *
     * @return array{tenant: Tenant, website: TenantWebsite, content: array<string, mixed>, domain: TenantDomain}|null
     */
    public function resolve(?string $rawHost): ?array
    {
        $hostname = $this->normalizer->normalize($rawHost);

        if ($hostname === null || $hostname === (string) config('platform.central_host')) {
            return null;
        }

        $domain = TenantDomain::query()
            ->with('tenant.segment')
            ->where('hostname', $hostname)
            ->where('status', DomainStatus::Verified)
            ->first();

        if ($domain === null || $domain->tenant === null || ! $domain->tenant->isActive()) {
            return null;
        }

        $segment = $domain->tenant->segment;

        if ($segment === null || ! $segment->active || $this->reserved->isReserved($segment->slug)) {
            return null;
        }

        $site = $this->liveSite($domain->tenant);

        return $site === null ? null : [...$site, 'domain' => $domain];
    }

    /**
     * Whether the official address of this company shows its site right now.
     */
    public function isLive(Tenant $tenant): bool
    {
        $tenant->loadMissing('segment');
        $segment = $tenant->segment;

        if (! $tenant->isActive() || $segment === null || ! $segment->active || $this->reserved->isReserved($segment->slug)) {
            return false;
        }

        return $this->liveSite($tenant) !== null;
    }

    /**
     * Every live site whose company and segment are active, for the central sitemap.
     *
     * @return list<array{tenant: Tenant, website: TenantWebsite, content: array<string, mixed>}>
     */
    public function liveSites(): array
    {
        $tenants = Tenant::query()
            ->with('segment')
            ->where('status', TenantStatus::Active)
            ->whereHas('segment', fn ($query) => $query->where('active', true))
            ->whereIn('id', TenantWebsite::query()->where('status', WebsiteStatus::Published)->whereNotNull('published_version_id')->select('tenant_id'))
            ->orderBy('id')
            ->get();

        // One query for the websites and one for the blocked companies, never one per company.
        $websites = TenantWebsite::query()->whereIn('tenant_id', $tenants->modelKeys())->get()->keyBy('tenant_id');
        $blocked = array_flip($this->blockedTenantIds(array_values(array_map(intval(...), $tenants->modelKeys()))));
        $sites = [];

        foreach ($tenants as $tenant) {
            $segment = $tenant->segment;

            if ($segment === null || $this->reserved->isReserved($segment->slug) || isset($blocked[$tenant->getKey()])) {
                continue;
            }

            $site = $this->siteOf($tenant, $websites->get($tenant->getKey()));

            if ($site !== null) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /**
     * @return array{tenant: Tenant, website: TenantWebsite, content: array<string, mixed>}|null
     */
    private function liveSite(Tenant $tenant): ?array
    {
        if ($this->blockedTenantIds([$tenant->getKey()]) !== []) {
            return null;
        }

        return $this->siteOf($tenant, TenantWebsite::query()->forTenant($tenant->id)->first());
    }

    /**
     * @return array{tenant: Tenant, website: TenantWebsite, content: array<string, mixed>}|null
     */
    private function siteOf(Tenant $tenant, ?TenantWebsite $website): ?array
    {
        if ($website === null || $website->status !== WebsiteStatus::Published || $website->published_version_id === null) {
            return null;
        }

        $content = $this->publishedContent($website);

        if ($content === null) {
            return null;
        }

        return ['tenant' => $tenant, 'website' => $website, 'content' => $content];
    }

    /**
     * With billing in force, a company whose subscription no longer allows access (suspended or cancelled) has no
     * public site, the same rule as the Regional Portal. While billing is off, subscriptions are history only.
     */
    /**
     * @param  list<int>  $tenantIds
     * @return list<int>
     */
    private function blockedTenantIds(array $tenantIds): array
    {
        if ($tenantIds === [] || ! $this->enforcement->active()) {
            return [];
        }

        $allowed = array_values(array_map(fn (SubscriptionStatus $status): string => $status->value, array_filter(SubscriptionStatus::cases(), fn (SubscriptionStatus $status): bool => $status->allowsAccess())));

        return array_values(Subscription::query()->whereIn('tenant_id', $tenantIds)->whereNotIn('status', $allowed)->distinct()->pluck('tenant_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function publishedContent(TenantWebsite $website): ?array
    {
        $versionId = (int) $website->published_version_id;

        return Cache::remember(
            'site:tenant:'.$website->tenant_id.':version:'.$versionId,
            3600,
            fn (): ?array => WebsiteVersion::query()->forTenant($website->tenant_id)->whereKey($versionId)->first()?->content,
        );
    }
}
