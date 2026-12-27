<?php

namespace App\Services\Sites;

use App\Enums\WaitingDeployAction;
use App\Models\CloudflareSetting;
use App\Models\CoolifyConnection;
use App\Models\Site;
use App\Models\User;
use App\Services\Cloudflare\CloudflareAccounts;
use App\Services\Cloudflare\CloudflareApiException;
use App\Services\Cloudflare\CloudflareClient;
use App\Services\Cloudflare\CloudflareHostname;
use App\Services\Cloudflare\CloudflareZoneService;
use App\Services\Coolify\CoolifyApiException;
use App\Services\Coolify\CoolifyAppGuard;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Ops\WaitingDeployQueue;
use Throwable;

class SiteLanding
{
    public const BIND_NO_APP = 'no_app';

    public const BIND_WAITING_DNS = 'waiting_dns';

    public const BIND_REDEPLOYED = 'redeployed';

    public const BIND_DEPLOY_BUSY = 'deploy_busy';

    /** The host's build cap was full: the redeploy waits in the Plane deploy line. */
    public const BIND_DEPLOY_QUEUED = 'deploy_queued';

    public function __construct(
        private readonly CloudflareZoneService $zones,
        private readonly CoolifyApplicationService $coolify,
    ) {}

    /**
     * Push the operator hosts to Coolify, then queue a rebuild. Coolify applies the
     * Traefik labels at deploy time, so a domain PATCH alone (`docker_compose_domains`,
     * or a Docker Image app's domains + labels) never makes a new host answer.
     * Returns one of the BIND_* outcomes for the flash.
     *
     * @throws SiteProvisionException when the Coolify PATCH itself fails
     */
    public function bindAndRedeploy(Site $site, ?User $actor = null, ?string $ip = null): string
    {
        $fresh = $site->fresh() ?? $site;
        app(CoolifyAppGuard::class)->assertSiteAs(SiteProvisionException::class, $fresh);
        if (! $fresh->canBindCoolifyDomains()) {
            return self::BIND_NO_APP;
        }

        if ($fresh->isWaitingOnDns()) {
            return self::BIND_WAITING_DNS;
        }

        $this->syncCoolifyDomains($fresh);
        $fresh->domains()->where('is_temporary', false)->update(['verified_at' => now()]);

        try {
            $outcome = app(WaitingDeployQueue::class)->request($fresh, WaitingDeployAction::Redeploy, ['force' => true], $actor, $ip);
        } catch (ComposePackException) {
            return self::BIND_DEPLOY_BUSY;
        }

        return $outcome->queued ? self::BIND_DEPLOY_QUEUED : self::BIND_REDEPLOYED;
    }

    public static function bindFlashSuffix(string $outcome): string
    {
        return match ($outcome) {
            self::BIND_REDEPLOYED => ' '.__('sites.flash.domain_redeploy_queued'),
            self::BIND_DEPLOY_BUSY => ' '.__('sites.flash.domain_deploy_busy'),
            self::BIND_DEPLOY_QUEUED => ' '.__('sites.flash.domain_deploy_queued'),
            self::BIND_WAITING_DNS => ' '.__('sites.flash.domain_waiting_dns'),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $zone
     */
    public function afterCloudflare(Site $site, CloudflareSetting $settings, array $zone): void
    {
        $status = strtolower(trim((string) ($zone['status'] ?? $site->cloudflare_zone_status ?? '')));
        $site->cloudflare_zone_status = $status !== '' ? $status : null;

        if (CloudflareHostname::zoneIsReady($status)) {
            $this->clearTemporaryRow($site);
            $site->temporary_domain = null;
            $site->save();

            return;
        }

        $site->save();
    }

    public function ensureTemporaryPreview(Site $site, CloudflareSetting $settings): void
    {
        if (CloudflareHostname::zoneIsReady($site->cloudflare_zone_status)) {
            return;
        }

        if (filled($site->temporary_domain)) {
            return;
        }

        $host = $this->zones->attachPreviewHost($site, $settings);
        $site->temporary_domain = $host;
        $site->domains()->updateOrCreate(
            ['domain' => $host],
            [
                'is_primary' => false,
                'is_www' => false,
                'is_temporary' => true,
            ],
        );
        $site->save();
    }

    /**
     * @return array{ready: bool, message: string, zone_status: string, nameservers: list<string>}
     */
    public function confirmDns(Site $site, ?int $actorUserId = null, ?string $ip = null): array
    {
        $settings = $this->settingsFor($site);
        $status = strtolower(trim((string) $site->cloudflare_zone_status));
        $nameservers = is_array($site->cloudflare_nameservers) ? array_values($site->cloudflare_nameservers) : [];

        if ($settings instanceof CloudflareSetting && filled($site->cloudflare_zone_id)) {
            try {
                $zone = CloudflareClient::fromSettings($settings)->getZone((string) $site->cloudflare_zone_id);
                $status = strtolower(trim((string) ($zone['status'] ?? $status)));
                $fromZone = $this->zones->nameservers($zone);
                if ($fromZone !== []) {
                    $nameservers = $fromZone;
                    $site->cloudflare_nameservers = $fromZone;
                }
            } catch (CloudflareApiException $exception) {
                throw new SiteProvisionException($exception->getMessage(), $exception->status, $exception);
            }
        }

        $site->cloudflare_zone_status = $status !== '' ? $status : $site->cloudflare_zone_status;
        $site->save();

        if (! CloudflareHostname::zoneIsReady($status)) {
            return [
                'ready' => false,
                'message' => __('sites.landing.dns_still_pending'),
                'zone_status' => $status,
                'nameservers' => $nameservers,
            ];
        }

        $temp = $site->temporary_domain;
        if ($settings instanceof CloudflareSetting && filled($temp)) {
            try {
                $this->zones->releasePreviewHost($site, $settings, (string) $temp);
            } catch (Throwable) {
                // Coolify/site row still move off the temp host.
            }
        }

        $this->clearTemporaryRow($site);
        $site->temporary_domain = null;
        $site->cloudflare_zone_status = $status !== '' ? $status : 'active';
        // The agent host must be one Coolify serves: the temp preview is gone, and a primary
        // promoted while its zone was pending may have left the agent on a host no longer bound.
        $agentHost = CloudflareHostname::host((string) (parse_url((string) $site->agent_base_url, PHP_URL_HOST) ?? ''));
        if ($agentHost !== '' && ! in_array($agentHost, $site->operatorHosts(), true)) {
            $site->agent_base_url = 'https://'.$site->primary_domain;
        }
        $site->save();
        $site->unsetRelation('domains');

        if ($settings instanceof CloudflareSetting) {
            $this->zones->refreshAliasZones($site, $settings);
        }

        $actor = $actorUserId !== null ? User::query()->find($actorUserId) : null;
        $outcome = $this->bindAndRedeploy($site, $actor instanceof User ? $actor : null, $ip);

        $site->auditLogs()->create([
            'actor_user_id' => $actorUserId,
            'action' => 'site.dns_confirmed',
            'after' => [
                'primary_domain' => $site->primary_domain,
                'hosts' => $site->operatorHosts(),
                'removed_temporary_domain' => $temp,
                'redeploy' => $outcome,
            ],
            'ip' => $ip,
        ]);

        return [
            'ready' => true,
            'message' => __('sites.landing.dns_confirmed').self::bindFlashSuffix($outcome),
            'zone_status' => (string) $site->cloudflare_zone_status,
            'nameservers' => $nameservers,
            'redeploy' => $outcome,
        ];
    }

    public function syncCoolifyDomains(Site $site): void
    {
        // Before the "no app" return below: a pooled site has none and must not look bound.
        app(CoolifyAppGuard::class)->assertSiteAs(SiteProvisionException::class, $site);

        if (! $site->canBindCoolifyDomains()) {
            return;
        }

        $current = $site->fresh() ?? $site;
        // Before any redirect label: where does the CMS itself send the primary?
        app(SiteCanonicalCheck::class)->refresh($current);
        $binding = $current->coolifyDomainBinding() ?: $site->coolifyDomainBinding();
        if ($binding === '') {
            return;
        }

        $connection = $site->coolifyConnection ?: CoolifyConnection::default();
        $coolify = $connection instanceof CoolifyConnection
            ? CoolifyApplicationService::forConnection($connection, $site)
            : $this->coolify->actingFor($site);

        try {
            $coolify->setDomains((string) $site->coolify_app_uuid, $binding, false, null, $current->primaryRedirectHosts());
        } catch (CoolifyApiException $exception) {
            throw new SiteProvisionException($exception->getMessage(), $exception->status, $exception);
        }
    }

    /**
     * Best effort: a Cloudflare failure must not undo the Plane removal, so it is
     * returned for the flash instead of thrown.
     *
     * @param  list<string>  $hosts
     */
    public function releaseHostDns(Site $site, array $hosts): ?string
    {
        if ($hosts === []) {
            return null;
        }

        $settings = $this->settingsFor($site);
        if (! $settings instanceof CloudflareSetting) {
            return null;
        }

        try {
            $this->zones->removeHostRecords($settings, $hosts);
        } catch (SiteProvisionException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    public function applyAliasDns(Site $site): void
    {
        $settings = $this->settingsFor($site);
        if (! $settings instanceof CloudflareSetting) {
            return;
        }

        $this->zones->ensureZoneAndDns($site, $settings);
    }

    private function settingsFor(Site $site): ?CloudflareSetting
    {
        if (filled($site->cloudflare_setting_id)) {
            $site->loadMissing('cloudflareAccount');
            $account = $site->cloudflareAccount;
            if ($account instanceof CloudflareSetting && $account->is_enabled && $account->hasCredentials()) {
                return $account;
            }
        }

        return CloudflareAccounts::default();
    }

    private function clearTemporaryRow(Site $site): void
    {
        $site->domains()->where('is_temporary', true)->delete();
    }
}
