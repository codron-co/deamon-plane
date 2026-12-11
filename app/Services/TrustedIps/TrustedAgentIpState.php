<?php

namespace App\Services\TrustedIps;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\TrustedAgentIpSetting;

/**
 * Which sites carry the current trusted agent IP list. Read from the per-site
 * push columns (hash of the last accepted list, last failure and its reason).
 */
final class TrustedAgentIpState
{
    public const IN_SYNC = 'in_sync';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    public const CMS_TOO_OLD = 'cms_too_old';

    public const NO_AGENT_SECRET = 'no_agent_secret';

    /** No list saved in Plane yet: nothing is pushed. */
    public const NOT_SET = 'not_set';

    /** Push errors that the same body will hit again: the job does not retry them. */
    public const PERMANENT_ERRORS = ['cms_too_old', 'no_agent_secret', 'no_base_url', 'not_set'];

    /**
     * Sites that receive the list: live ones (a deploy in progress is still live).
     *
     * @return list<string>
     */
    public static function liveStatuses(): array
    {
        return [SiteStatus::Active->value, SiteStatus::Deploying->value];
    }

    public static function forSite(Site $site, ?TrustedAgentIpSetting $setting = null): string
    {
        $setting ??= TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            return self::NOT_SET;
        }

        if (! $site->hasAgentSecret()) {
            return self::NO_AGENT_SECRET;
        }

        $pushedAt = $site->getAttribute('trusted_ips_pushed_at');
        $failedAt = $site->getAttribute('trusted_ips_push_failed_at');
        $failedLast = $failedAt !== null && ($pushedAt === null || $failedAt > $pushedAt);

        if ($failedLast) {
            return $site->getAttribute('trusted_ips_push_error') === 'cms_too_old' ? self::CMS_TOO_OLD : self::FAILED;
        }

        if ($pushedAt !== null && hash_equals((string) $setting->ips_hash, (string) $site->getAttribute('trusted_ips_pushed_hash'))) {
            return self::IN_SYNC;
        }

        return self::PENDING;
    }

    /**
     * @return array{state: string, pushed_at: string|null, failed_at: string|null, error: string|null, site_reports: array{count: int, updated_at: string|null}|null}
     */
    public static function siteDetail(Site $site, ?TrustedAgentIpSetting $setting = null): array
    {
        $time = static fn (mixed $value): ?string => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : null;

        return [
            'state' => self::forSite($site, $setting),
            'pushed_at' => $time($site->getAttribute('trusted_ips_pushed_at')),
            'failed_at' => $time($site->getAttribute('trusted_ips_push_failed_at')),
            'error' => $site->getAttribute('trusted_ips_push_error'),
            'site_reports' => $site->reportedTrustedIps(),
        ];
    }

    /**
     * Fleet summary over live sites: counts per state and the slugs that need attention.
     *
     * @return array{total: int, counts: array<string, int>, failed: list<array{id: string, slug: string, name: string, error: string|null}>, cms_too_old: list<string>, pending: list<string>, no_agent_secret: list<string>}
     */
    public static function summary(?TrustedAgentIpSetting $setting = null): array
    {
        $setting ??= TrustedAgentIpSetting::current();
        $counts = array_fill_keys([self::IN_SYNC, self::PENDING, self::FAILED, self::CMS_TOO_OLD, self::NO_AGENT_SECRET, self::NOT_SET], 0);
        $failed = [];
        $lists = [self::CMS_TOO_OLD => [], self::PENDING => [], self::NO_AGENT_SECRET => []];

        $sites = Site::query()
            ->whereIn('status', self::liveStatuses())
            ->orderBy('slug')
            ->get(['id', 'slug', 'name', 'agent_secret_encrypted', 'trusted_ips_pushed_hash', 'trusted_ips_pushed_at', 'trusted_ips_push_failed_at', 'trusted_ips_push_error']);

        foreach ($sites as $site) {
            $state = self::forSite($site, $setting);
            $counts[$state]++;
            if ($state === self::FAILED) {
                $failed[] = ['id' => (string) $site->id, 'slug' => (string) $site->slug, 'name' => (string) $site->name, 'error' => $site->getAttribute('trusted_ips_push_error')];
            } elseif (array_key_exists($state, $lists)) {
                $lists[$state][] = (string) $site->slug;
            }
        }

        return [
            'total' => $sites->count(),
            'counts' => $counts,
            'failed' => $failed,
            'cms_too_old' => $lists[self::CMS_TOO_OLD],
            'pending' => $lists[self::PENDING],
            'no_agent_secret' => $lists[self::NO_AGENT_SECRET],
        ];
    }

    /**
     * The site should get a push now: a list exists and the site has not accepted it,
     * or its last push failed for a reason a retry can fix.
     */
    public static function needsPush(Site $site, ?TrustedAgentIpSetting $setting = null): bool
    {
        return in_array(self::forSite($site, $setting), [self::PENDING, self::FAILED], true);
    }
}
