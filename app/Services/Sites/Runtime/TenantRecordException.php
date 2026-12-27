<?php

namespace App\Services\Sites\Runtime;

/**
 * A site has no valid tenant record. Messages name keys and hosts, never env values.
 */
final class TenantRecordException extends SiteRuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(
        string $slug,
        public readonly array $problems,
    ) {
        parent::__construct((string) __('sites.runtime.invalid_record', ['site' => $slug, 'problems' => implode(' ', $problems)]));
    }
}
