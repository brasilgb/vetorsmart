<?php

namespace App\Services\Websites;

use App\Enums\GrowthEventType;
use App\Enums\WebsiteStatus;
use App\Models\Segment;
use App\Models\Tenant;
use App\Models\TenantWebsite;
use App\Models\User;
use App\Models\WebsiteVersion;
use App\Services\AuditLogger;
use App\Services\GrowthEventRecorder;
use App\Services\Portal\PortalDirectory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Draft editing, atomic publication and unpublication of a company's site.
 */
class WebsiteService
{
    public const string TEMPLATE_LABEL_FALLBACK = 'Modelo base';

    public function __construct(
        private WebsiteSnapshotBuilder $builder,
        private AuditLogger $auditLogger,
        private GrowthEventRecorder $growth,
        private WebsiteMedia $media,
        private PortalDirectory $portal,
    ) {}

    /**
     * The company's site, created on first access with empty draft content.
     */
    public function ensure(Tenant $tenant): TenantWebsite
    {
        return TenantWebsite::query()->forTenant($tenant)->firstOrCreate(
            ['tenant_id' => $tenant->getKey()],
            [
                'name' => $tenant->name,
                'template' => 'base',
                'status' => WebsiteStatus::Draft,
                // A new site starts in the company's color, chosen in Configurações.
                'draft_content' => [...WebsiteDraft::defaults(), 'accent_color' => SegmentTheme::hex($tenant->settings?->brand_color) ?? WebsiteDraft::defaults()['accent_color']],
            ],
        );
    }

    /**
     * Save changes to the draft only. Visitors do not see them until publication.
     *
     * @param  array<string, mixed>  $changes  validated fields
     */
    public function saveDraft(Tenant $tenant, array $changes, User $actor): TenantWebsite
    {
        $website = $this->ensure($tenant);

        $draft = array_merge($website->draft_content ?? WebsiteDraft::defaults(), $changes);

        $website->draft_content = $draft;
        $firstConfiguration = $website->configured_at === null;

        if ($firstConfiguration) {
            $website->configured_at = now();
        }

        $website->save();

        if ($firstConfiguration) {
            $this->growth->record($tenant, GrowthEventType::WebsiteConfigured, $website);
        }

        $this->auditLogger->record('website.draft_saved', $tenant, $website, ['fields' => array_keys($changes)], $actor);

        return $website;
    }

    /**
     * Freeze the current draft into a new immutable version and point the site at it.
     * Everything happens in one transaction: visitors see either the old version or the new one.
     */
    public function publish(Tenant $tenant, User $actor): WebsiteVersion
    {
        $website = $this->ensure($tenant);

        return DB::transaction(function () use ($tenant, $website, $actor): WebsiteVersion {
            $tenant->loadMissing('segment');

            $content = $this->builder->build($tenant, $website->draft_content ?? [], $this->templateLabel($tenant));

            $nextVersion = (int) WebsiteVersion::query()->where('tenant_website_id', $website->getKey())->max('version') + 1;

            $version = WebsiteVersion::create([
                'tenant_id' => $tenant->getKey(),
                'tenant_website_id' => $website->getKey(),
                'version' => $nextVersion,
                'content' => $content,
                'published_by' => $actor->getKey(),
                'published_at' => now(),
            ]);

            $website->forceFill([
                'status' => WebsiteStatus::Published,
                'published_version_id' => $version->getKey(),
                'published_at' => now(),
                'unpublished_at' => null,
            ])->save();

            $this->growth->record($tenant, GrowthEventType::WebsitePublished, $website);
            $this->auditLogger->record('website.published', $tenant, $website, ['version' => $nextVersion], $actor);

            DB::afterCommit(function () use ($tenant, $website, $content): void {
                $this->media->prune($tenant, [$website->draft_content ?? [], $content]);
                $this->portal->sync($tenant);
            });

            return $version;
        });
    }

    /**
     * The company's consent to appear in the Regional Portal. It takes effect at once: turning it off removes the
     * company from the directory immediately; turning it on lists only what is already published.
     */
    public function setPortalListing(Tenant $tenant, bool $listed, User $actor): TenantWebsite
    {
        $website = $this->ensure($tenant);

        if ((bool) $website->portal_listed !== $listed) {
            $website->forceFill(['portal_listed' => $listed, 'portal_listed_at' => $listed ? now() : null])->save();
            $this->auditLogger->record($listed ? 'website.portal_listed' : 'website.portal_unlisted', $tenant, $website, [], $actor);
        }

        $this->portal->sync($tenant);

        return $website;
    }

    /**
     * Draft key of each kind of site image (the photo of a service lives in service_details).
     */
    public const array IMAGE_KEYS = ['logo' => 'logo', 'hero' => 'hero', 'about' => 'about_photo'];

    /**
     * Replace the logo, the main image or the "Quem somos" photo of the draft. The published site keeps its own image
     * until the next publication; an earlier draft image that nothing uses any more is removed.
     */
    public function storeImage(Tenant $tenant, string $kind, UploadedFile $upload, User $actor): TenantWebsite
    {
        $stored = $this->media->store($tenant, $kind, $upload);
        $website = $this->saveDraft($tenant, [self::IMAGE_KEYS[$kind] => $stored], $actor);
        $this->pruneMedia($tenant, $website);

        return $website;
    }

    /**
     * Take the logo, the main image or the "Quem somos" photo out of the draft.
     */
    public function removeImage(Tenant $tenant, string $kind, User $actor): TenantWebsite
    {
        $website = $this->saveDraft($tenant, [self::IMAGE_KEYS[$kind] => null], $actor);
        $this->pruneMedia($tenant, $website);

        return $website;
    }

    /**
     * Photo of one service of the company in the draft (null removes it). The service always belongs to the company of
     * the session; the caller resolves it with forTenant.
     */
    public function setServicePhoto(Tenant $tenant, int $serviceId, ?UploadedFile $upload, User $actor): TenantWebsite
    {
        $website = $this->ensure($tenant);
        $details = is_array($website->draft_content['service_details'] ?? null) ? $website->draft_content['service_details'] : [];
        $detail = is_array($details[(string) $serviceId] ?? null) ? $details[(string) $serviceId] : [];
        $detail['photo'] = $upload === null ? null : $this->media->store($tenant, 'service', $upload);
        $details[(string) $serviceId] = $detail;

        $website = $this->saveDraft($tenant, ['service_details' => $details], $actor);
        $this->pruneMedia($tenant, $website);

        return $website;
    }

    /**
     * Content of the version visitors see now, or null when the site was never published.
     *
     * @return array<string, mixed>|null
     */
    public function publishedContent(TenantWebsite $website): ?array
    {
        if ($website->published_version_id === null) {
            return null;
        }

        return WebsiteVersion::query()->forTenant($website->tenant_id)->whereKey($website->published_version_id)->first()?->content;
    }

    private function pruneMedia(Tenant $tenant, TenantWebsite $website): void
    {
        $this->media->prune($tenant, array_values(array_filter([$website->draft_content ?? [], $this->publishedContent($website) ?? []])));
    }

    /**
     * Take the site offline without deleting its data or its published history.
     */
    public function unpublish(Tenant $tenant, User $actor): TenantWebsite
    {
        $website = $this->ensure($tenant);

        $website->forceFill([
            'status' => WebsiteStatus::Unpublished,
            'unpublished_at' => now(),
        ])->save();

        $this->auditLogger->record('website.unpublished', $tenant, $website, [], $actor);
        $this->portal->sync($tenant);

        return $website;
    }

    /**
     * Whether the site as it would be published now (draft, catalog and company data) differs from the published
     * version: the visitors still see the old one until the company publishes again.
     */
    public function hasUnpublishedChanges(Tenant $tenant): bool
    {
        $website = $this->ensure($tenant);
        $published = $this->publishedContent($website);

        return $published !== null && $this->previewContent($tenant) != $published;
    }

    /**
     * The site as it would be published now (also compared with the published version by hasUnpublishedChanges).
     *
     * @return array<string, mixed>
     */
    public function previewContent(Tenant $tenant): array
    {
        $website = $this->ensure($tenant);
        $tenant->loadMissing('segment');

        return $this->builder->build($tenant, $website->draft_content ?? [], $this->templateLabel($tenant));
    }

    private function templateLabel(Tenant $tenant): string
    {
        $name = $tenant->segment_id === null ? null : Segment::query()->whereKey($tenant->segment_id)->value('name');

        return is_string($name) && $name !== '' ? $name : self::TEMPLATE_LABEL_FALLBACK;
    }
}
