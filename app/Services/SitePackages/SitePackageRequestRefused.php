<?php

namespace App\Services\SitePackages;

use RuntimeException;

/** A decision on a package request that was not carried out; the message is for the panel. */
final class SitePackageRequestRefused extends RuntimeException
{
    /** @param  'closed'|'changed'  $reason */
    public static function because(string $reason): self
    {
        return new self((string) __('site_package_requests.errors.'.$reason));
    }

    /**
     * @param  list<string>  $blockers
     */
    public static function blocked(array $blockers): self
    {
        return new self(implode(' ', $blockers));
    }
}
