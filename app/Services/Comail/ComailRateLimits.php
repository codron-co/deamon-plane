<?php

namespace App\Services\Comail;

use App\Models\MailPackage;
use App\Models\Site;
use App\Models\SiteComailDomain;
use Illuminate\Support\Facades\Log;

/**
 * Hourly send limit of a mail domain: its override, else the package value.
 *
 * mailcow is written only for domains Plane knows, and a value somebody set by
 * hand on mailcow is left alone unless the domain has an override.
 */
class ComailRateLimits
{
    public const FRAME = 'h';

    /** The limit is (to be) written. */
    public const CHANGE = 'change';

    /** mailcow already has it. */
    public const SAME = 'same';

    /** A hand-set value on mailcow and no override: never touched. */
    public const MANUAL = 'manual';

    /** Every package had this value before the limits were split; it counts as Plane's own. */
    private const LEGACY_DEFAULT = 300;

    /**
     * Changes of a package or override reach mailcow only with this switch on.
     */
    public static function enforced(): bool
    {
        return (bool) config('ops.comail.rate_limits_enforced', false);
    }

    public function effective(SiteComailDomain $row, ?MailPackage $package = null): int
    {
        $override = (int) $row->rate_limit_override;

        if ($override > 0) {
            return $override;
        }

        $site = $row->site;

        return ($package ?? ($site instanceof Site ? MailPackage::forSite($site) : MailPackage::default()))->rateLimitPerHour();
    }

    /**
     * What would happen to the domain; reads mailcow, writes nothing.
     *
     * @return array{action: string, current: int|null, frame: string|null, target: int}
     */
    public function plan(SiteComailDomain $row, MailcowClient $client, ?MailPackage $package = null): array
    {
        $target = $this->effective($row, $package);
        $current = $client->domainRateLimit($row->domain);
        $hourly = $current['frame'] === self::FRAME;

        $action = match (true) {
            $hourly && $current['value'] === $target => self::SAME,
            // An override is the operator's word for this domain.
            (int) $row->rate_limit_override > 0 => self::CHANGE,
            // No limit at all: nothing was set by hand.
            $current['value'] === null => self::CHANGE,
            $hourly && in_array($current['value'], [self::LEGACY_DEFAULT, $row->rate_limit_applied], true) => self::CHANGE,
            default => self::MANUAL,
        };

        return ['action' => $action, 'current' => $current['value'], 'frame' => $current['frame'], 'target' => $target];
    }

    /**
     * Writes the plan. Callers check enforced() first.
     *
     * @return array{action: string, current: int|null, frame: string|null, target: int}
     */
    public function apply(SiteComailDomain $row, MailcowClient $client, ?MailPackage $package = null): array
    {
        $plan = $this->plan($row, $client, $package);
        if ($plan['action'] === self::MANUAL) {
            return $plan;
        }

        if ($plan['action'] === self::CHANGE) {
            $client->setDomainRateLimit($row->domain, $plan['target'], self::FRAME);
            $site = $row->site;
            $audit = $site instanceof Site ? $site->auditLogs() : null;
            $audit?->create([
                'actor_user_id' => null,
                'action' => 'comail.rate_limit_applied',
                'before' => ['domain' => $row->domain, 'value' => $plan['current'], 'frame' => $plan['frame']],
                'after' => ['domain' => $row->domain, 'value' => $plan['target'], 'frame' => self::FRAME],
            ]);
        }

        $this->remember($row, $plan['target']);

        return $plan;
    }

    /**
     * Records that mailcow has Plane's own value (Plane's table only), so a later
     * package change still reaches the domain instead of taking it for hand-set.
     */
    public function remember(SiteComailDomain $row, int $limit): void
    {
        if ($row->rate_limit_applied !== $limit) {
            $row->forceFill(['rate_limit_applied' => $limit])->save();
        }
    }

    /**
     * After a package or override change: does nothing while the switch is off,
     * and a mailcow error never breaks the caller.
     */
    public function applyIfEnforced(SiteComailDomain $row, MailcowClient $client, ?MailPackage $package = null): void
    {
        if (! self::enforced()) {
            return;
        }

        try {
            $this->apply($row, $client, $package);
        } catch (MailcowException $exception) {
            Log::warning('comail.rate_limit_failed', [
                'site_id' => $row->site_id,
                'domain' => $row->domain,
                'error' => $exception->providerKey ?? $exception->error,
            ]);
            $row->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 500)])->save();
        }
    }
}
