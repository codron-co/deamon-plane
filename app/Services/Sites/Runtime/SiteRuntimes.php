<?php

namespace App\Services\Sites\Runtime;

use App\Models\Site;

final class SiteRuntimes
{
    public function __construct(
        private readonly DedicatedRuntime $dedicated,
        private readonly PoolRuntime $pool,
    ) {}

    public function for(Site $site): SiteRuntime
    {
        return $site->isPooled() ? $this->pool : $this->dedicated;
    }
}
