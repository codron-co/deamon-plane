<?php

namespace App\Services\Sites\Runtime;

use App\Enums\AppInstanceKind;
use App\Models\AppInstance;
use App\Models\Site;
use App\Models\User;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Sites\SiteEnvEditor;
use App\Services\Sites\SiteLanding;
use App\Services\Sites\SiteLifecycle;
use App\Services\Sites\SiteProvisioner;

/**
 * A site with its own Coolify application. Only forwards to the services the panel
 * already uses; their behaviour and exceptions are unchanged.
 */
final class DedicatedRuntime implements SiteRuntime
{
    public function __construct(
        private readonly SiteProvisioner $provisioner,
        private readonly SiteLanding $landing,
        private readonly SiteLifecycle $lifecycle,
        private readonly SiteEnvEditor $env,
    ) {}

    public function kind(): AppInstanceKind
    {
        return AppInstanceKind::Dedicated;
    }

    public function provision(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->provisioner->start($site, $actor, $ip);
    }

    public function bindDomains(Site $site, ?User $actor = null, ?string $ip = null): string
    {
        return $this->landing->bindAndRedeploy($site, $actor, $ip);
    }

    public function writeSettings(Site $site, #[\SensitiveParameter] array $values): void
    {
        if (blank($site->coolify_app_uuid)) {
            throw new SiteRuntimeException((string) __('site_ops.pack.missing_app'));
        }

        // The panel's rules (site_env): all keys are checked before the first write.
        foreach (array_keys($values) as $key) {
            $refusal = $this->env->refusal((string) $key);
            if ($refusal !== null) {
                throw new SiteRuntimeException($refusal);
            }
        }

        $coolify = CoolifyApplicationService::forSite($site);
        foreach ($values as $key => $value) {
            $this->env->set($site, $coolify, (string) $key, $value);
        }
    }

    public function suspend(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->lifecycle->deactivate($site, $actor, $ip);
    }

    public function resume(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->lifecycle->activate($site, $actor, $ip);
    }

    public function delete(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->lifecycle->purge($site, $actor, $ip);
    }

    public function move(Site $site, AppInstance $target, ?User $actor = null, ?string $ip = null): void
    {
        throw SiteRuntimeException::notYet('move', $site->slug);
    }
}
