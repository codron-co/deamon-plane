<?php

namespace App\Services\Sites\Runtime;

use App\Enums\AppInstanceKind;
use App\Enums\TenantState;
use App\Models\AppInstance;
use App\Models\Site;
use App\Models\User;

/**
 * A site in a shared pool. Works out the tenant record an operation should lead to
 * and stops there: Plane has no way to send a record to a pool yet, so every
 * operation throws after the record was built (a site that has no valid record fails
 * with that reason instead). No revision is used up and nothing is stored.
 */
final class PoolRuntime implements SiteRuntime
{
    public function __construct(
        private readonly TenantRecordBuilder $records,
    ) {}

    public function kind(): AppInstanceKind
    {
        return AppInstanceKind::Pool;
    }

    /**
     * The record the pool should hold for this site.
     *
     * @param  array<string, string>  $settings  extra site env
     */
    public function desiredRecord(Site $site, ?TenantState $state = null, #[\SensitiveParameter] array $settings = []): TenantRecord
    {
        return $this->records->preview($site, $state, $settings);
    }

    public function provision(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->send('provision', $this->desiredRecord($site, TenantState::Active));
    }

    public function bindDomains(Site $site, ?User $actor = null, ?string $ip = null): string
    {
        $this->send('bind domains', $this->desiredRecord($site));
    }

    public function writeSettings(Site $site, #[\SensitiveParameter] array $values): void
    {
        $this->send('write settings', $this->desiredRecord($site, settings: $values));
    }

    public function suspend(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->send('suspend', $this->desiredRecord($site, TenantState::Suspended));
    }

    public function resume(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        $this->send('resume', $this->desiredRecord($site, TenantState::Active));
    }

    public function delete(Site $site, ?User $actor = null, ?string $ip = null): void
    {
        // Contract v1 has no "remove this tenant"; suspended is the last state it can express.
        $this->send('delete', $this->desiredRecord($site, TenantState::Suspended));
    }

    public function move(Site $site, AppInstance $target, ?User $actor = null, ?string $ip = null): void
    {
        // Files are copied while the site is read-only (design, section 6).
        $this->send('move', $this->desiredRecord($site, TenantState::ReadOnly));
    }

    private function send(string $operation, TenantRecord $record): never
    {
        throw SiteRuntimeException::notYet($operation, $record->slug);
    }
}
