<?php

namespace App\Services\SitePackages;

use App\Models\Site;
use App\Models\SiteAgreement;

/**
 * Does this site still need an entitlement push? Used by the hourly reconcile
 * and after a finished deploy.
 */
final class SiteEntitlementsDrift
{
    /**
     * @param  bool  $afterDeploy  the CMS may just have been upgraded: an earlier "unsupported" is tried again
     */
    public static function needsPush(Site $site, bool $afterDeploy = false): bool
    {
        $agreement = $site->agreement;
        if (! $agreement instanceof SiteAgreement || ! $site->hasAgentSecret()) {
            return false;
        }

        if ($agreement->push_error === 'unsupported') {
            return $afterDeploy || $site->supportsEntitlements();
        }

        if ($agreement->push_error === 'stale_revision' && ! $afterDeploy) {
            // The CMS holds a newer revision than Plane: somebody has to look (manual push).
            return false;
        }

        if ($agreement->pushState() !== SiteAgreement::PUSH_IN_SYNC) {
            return true;
        }

        // The CMS learned to take Plane's address since the last push, or the address changed.
        $connection = $agreement->site_package_id === null ? null : SiteEntitlements::connectionHash(SiteEntitlements::connection($site));
        if ($connection !== null && $connection !== $agreement->pushed_connection) {
            return true;
        }

        // The CMS lost or never kept what Plane pushed (restored database). Only a health
        // read after the push can tell.
        $reported = $site->reportedEntitlements();

        return $reported !== null
            && $agreement->pushed_at !== null
            && $site->last_health_at !== null
            && $site->last_health_at->greaterThan($agreement->pushed_at)
            && $reported['revision'] !== $agreement->pushed_revision;
    }
}
