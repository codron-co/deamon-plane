<?php

namespace App\Services\Sites\Runtime;

use App\Enums\AppInstanceKind;
use App\Models\AppInstance;
use App\Models\Site;
use App\Models\User;

/**
 * What Plane can do with a running site, wherever it runs. SiteRuntimes::for() picks
 * the implementation: the site's own Coolify application, or a place in a pool.
 *
 * A method returns only when the work was done or queued; everything else throws.
 */
interface SiteRuntime
{
    public function kind(): AppInstanceKind;

    public function provision(Site $site, ?User $actor = null, ?string $ip = null): void;

    /**
     * @return string one of SiteLanding::BIND_*
     */
    public function bindDomains(Site $site, ?User $actor = null, ?string $ip = null): string;

    /**
     * @param  array<string, string>  $values  env key => value
     */
    public function writeSettings(Site $site, #[\SensitiveParameter] array $values): void;

    public function suspend(Site $site, ?User $actor = null, ?string $ip = null): void;

    public function resume(Site $site, ?User $actor = null, ?string $ip = null): void;

    /**
     * Removes the site and its data for good.
     */
    public function delete(Site $site, ?User $actor = null, ?string $ip = null): void;

    public function move(Site $site, AppInstance $target, ?User $actor = null, ?string $ip = null): void;
}
