<?php

namespace App\Enums;

/**
 * `state` of a tenant record (shared pool contract v1).
 */
enum TenantState: string
{
    case Active = 'active';

    /** Writing requests answer 503. */
    case ReadOnly = 'readonly';

    /** Every request answers 503. */
    case Maintenance = 'maintenance';

    /** 503, and the queue worker and scheduler stop too. */
    case Suspended = 'suspended';

    /** The pool drops the tenant's settings and keeps the record as a tombstone; the data folder stays. */
    case Removed = 'removed';

    /**
     * What a pool should do with a site in this Plane status. A site that Plane marks
     * `error` or `deploying` keeps serving, as its own container does today.
     */
    public static function fromSiteStatus(SiteStatus $status): self
    {
        return match ($status) {
            SiteStatus::Active, SiteStatus::Deploying, SiteStatus::Error => self::Active,
            SiteStatus::Draft, SiteStatus::Provisioning => self::Maintenance,
            SiteStatus::Stopped, SiteStatus::Archived => self::Suspended,
        };
    }
}
