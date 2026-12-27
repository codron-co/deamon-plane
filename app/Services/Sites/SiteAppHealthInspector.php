<?php

namespace App\Services\Sites;

use App\Enums\CoolifyEnvKind;
use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Models\CoolifyEnvDefault;
use App\Models\Deployment;
use App\Models\Site;
use App\Services\Agent\SiteHealthEvaluator;
use App\Services\Coolify\CoolifyApiException;
use App\Services\Coolify\CoolifyAppEnvSync;
use App\Services\Coolify\CoolifyApplicationService;
use App\Services\Coolify\Dto\CoolifyApplication;
use App\Services\Coolify\Dto\CoolifyEnvironmentVariable;
use App\Services\Coolify\Dto\CreateComposeAppRequest;
use App\Services\Coolify\SharedApplicationException;

class SiteAppHealthInspector
{
    /**
     * Keys that must be filled even when the channel catalog has not been synced yet.
     * No MYSQL_ROOT_PASSWORD: since CMS 1.2.86 a site has no MySQL container of its own.
     *
     * @var list<string>
     */
    private const COMPOSE_REQUIRED_FALLBACK = ['DB_PASSWORD', 'APP_KEY'];

    public function __construct(
        private readonly SiteHealthEvaluator $agentHealth,
    ) {}

    public function inspect(Site $site, bool $live = true): SiteAppHealthReport
    {
        $issues = $this->localIssues($site);
        $buildPack = null;
        $composeLocation = null;

        if ($live && filled($site->coolify_app_uuid)) {
            try {
                $coolify = CoolifyApplicationService::forSite($site);
                $app = $coolify->getApp((string) $site->coolify_app_uuid);
                $buildPack = $app->buildPack;
                $composeLocation = $app->dockerComposeLocation;
                $issues = $this->mergeIssues($issues, $this->livePackIssues($app, $site));

                // A Docker Image app runs on the same catalog env (it has no compose file at all).
                if ($app->isComposePack() || $app->isDockerImagePack()) {
                    $envs = $this->envMap($coolify->listEnvs((string) $site->coolify_app_uuid));
                    $issues = $this->mergeIssues($issues, $this->liveEnvIssues($site, $envs));
                }

                if ($site->canBindCoolifyDomains()) {
                    $issues = $this->mergeIssues($issues, $this->liveDomainIssues($site, $app));
                }
            } catch (CoolifyApiException $exception) {
                $issues = $this->mergeIssues($issues, [
                    new SiteAppHealthIssue($exception instanceof SharedApplicationException ? 'app_shared' : 'coolify_unreachable'),
                ]);
            }
        }

        $unique = $this->mergeIssues([], $issues);
        $report = new SiteAppHealthReport(
            checked: true,
            ok: $unique === [],
            buildPack: $buildPack,
            composeLocation: $composeLocation,
            issues: $unique,
            checkedAt: now(),
        );

        $site->last_app_health_at = $report->checkedAt;
        $site->last_app_health_payload = $report->toArray();
        SiteFilterVerdict::applyApp($site);
        $site->save();

        return $report;
    }

    public function localReport(Site $site): SiteAppHealthReport
    {
        $issues = $this->localIssues($site);

        return new SiteAppHealthReport(
            checked: false,
            ok: $issues === [],
            buildPack: null,
            composeLocation: null,
            issues: $issues,
            checkedAt: null,
        );
    }

    /**
     * @return list<SiteAppHealthIssue>
     */
    public function localIssues(Site $site): array
    {
        $status = $site->status instanceof SiteStatus
            ? $site->status
            : SiteStatus::tryFrom((string) $site->status);

        // Not running yet — do not invent "failed deploy" / "agent down" noise.
        if (in_array($status, [SiteStatus::Draft, SiteStatus::Provisioning], true)) {
            return [];
        }

        // Failed provision: only "no Coolify app". Redeploy / agent check are the wrong CTA.
        if ($status === SiteStatus::Error) {
            $issues = [];
            if (blank($site->coolify_app_uuid) && ! $site->isPooled()) {
                $issues[] = new SiteAppHealthIssue('missing_app');
            }
            if ($site->hasDockerfileBuildPackWarning()) {
                $issues[] = new SiteAppHealthIssue('dockerfile_pack', 'migrate_compose');
            }

            return $issues;
        }

        $issues = [];

        if (blank($site->coolify_app_uuid) && ! $site->isPooled()) {
            $issues[] = new SiteAppHealthIssue('missing_app');
        }

        if ($site->hasDockerfileBuildPackWarning()) {
            $issues[] = new SiteAppHealthIssue('dockerfile_pack', 'migrate_compose');
        }

        if (! $site->hasAgentSecret()) {
            $issues[] = new SiteAppHealthIssue(
                'missing_agent_secret',
                filled($site->coolify_app_uuid) ? 'inject_secret' : null,
            );
        }

        $latest = $this->latestDeployment($site);

        if ($latest?->status === DeploymentStatus::Failed) {
            $issues[] = $this->failedDeployIssue($site, $latest);
        }

        // The proxy is serving the placeholder page for this host: the container is
        // down, not the agent. Restart is the fix, not "check agent".
        if ($this->agentHealth->isProxyFallback($site)) {
            $issues[] = new SiteAppHealthIssue(
                'app_not_running',
                filled($site->coolify_app_uuid) ? 'restart_app' : null,
            );
        } elseif ($site->hasAgentSecret() && $this->agentHealth->isAgentFailing($site)) {
            $issues[] = new SiteAppHealthIssue('agent_unhealthy', 'check_health');
        }

        // themes/default on the volume is older than the CMS image: core:: pages can
        // 500. The health poll already restarts once (CoreThemeHealer); this row stays
        // until a poll reports the copy in sync.
        if ($this->agentHealth->isCoreThemeStale($site)) {
            $issues[] = new SiteAppHealthIssue(
                'core_theme_stale',
                filled($site->coolify_app_uuid) ? 'restart_app' : null,
            );
        }

        return $issues;
    }

    /**
     * A diagnosed failure names itself (code as key) and offers the first fix the
     * classifier allows; an undiagnosed one keeps the generic redeploy.
     */
    private function failedDeployIssue(Site $site, Deployment $latest): SiteAppHealthIssue
    {
        $diagnosis = $latest->diagnosis();
        $hasApp = filled($site->coolify_app_uuid);

        if ($diagnosis === null || $diagnosis->isUnknown()) {
            return new SiteAppHealthIssue('deploy_failed', $hasApp ? 'redeploy' : null);
        }

        $fix = $diagnosis->fixes[0] ?? null;

        return new SiteAppHealthIssue('deploy_diagnosed', $hasApp ? $fix : null, $diagnosis->code);
    }

    /**
     * Persist display merge without Coolify HTTP (after deploy sync / poll).
     */
    public function refreshLocalCached(Site $site): SiteAppHealthReport
    {
        $stored = SiteAppHealthReport::fromStored($site);
        $merged = $stored->checked
            ? SiteAppHealthReport::mergeLocalInto($stored, $site)
            : $this->localReport($site);

        $site->last_app_health_at = now();
        $site->last_app_health_payload = $merged->toArray();
        SiteFilterVerdict::applyApp($site);
        $site->save();

        return $merged;
    }

    /**
     * Latest deployment by Coolify/started clock, then id.
     */
    public function latestDeployment(Site $site): ?Deployment
    {
        if ($site->relationLoaded('deployments')) {
            return $site->deployments
                ->sortByDesc(fn ($d) => [
                    $d->started_at?->getTimestamp() ?? 0,
                    $d->id,
                ])
                ->first();
        }

        return $site->deployments()
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<SiteAppHealthIssue>
     */
    private function livePackIssues(CoolifyApplication $app, Site $site): array
    {
        $issues = [];

        if ($app->isDockerfilePack()) {
            $issues[] = new SiteAppHealthIssue('dockerfile_pack', 'migrate_compose');
        }

        if ($app->isComposePack()) {
            $expected = CreateComposeAppRequest::DEFAULT_COMPOSE_LOCATION;
            $actual = trim((string) $app->dockerComposeLocation);
            if ($actual !== '' && $actual !== $expected && $actual !== ltrim($expected, '/')) {
                $issues[] = new SiteAppHealthIssue('wrong_compose_file', 'migrate_compose');
            }
        }

        // Coolify reports the compose stack as `exited:unhealthy` / `degraded:*` when a
        // container died under `restart: no`. A deliberately stopped site is not an issue.
        $status = $site->status instanceof SiteStatus ? $site->status : SiteStatus::tryFrom((string) $site->status);
        if ($status !== SiteStatus::Stopped && self::looksDown($app->status)) {
            $issues[] = new SiteAppHealthIssue('app_not_running', 'restart_app');
        }

        return $issues;
    }

    public static function looksDown(?string $coolifyStatus): bool
    {
        $status = strtolower(trim((string) $coolifyStatus));
        if ($status === '') {
            return false;
        }

        foreach (['exited', 'degraded', 'crashed', 'dead', 'restarting'] as $token) {
            if (str_contains($status, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $envs
     * @return list<SiteAppHealthIssue>
     */
    private function liveEnvIssues(Site $site, array $envs): array
    {
        $issues = [];

        [$required, $statics, $siteRows] = $this->catalogExpectations($site);

        foreach ($required as $key) {
            if ($this->isBlank($envs[$key] ?? null) || $this->isPlaceholder($envs[$key] ?? null)) {
                $issues[] = new SiteAppHealthIssue('missing_env', 'sync_env', $key);
            }
        }

        foreach ($statics as $key => $expected) {
            $current = trim((string) ($envs[$key] ?? ''));
            if ($current !== '' && strcasecmp($current, $expected) !== 0) {
                $issues[] = new SiteAppHealthIssue('wrong_env', 'sync_env', $key);
            }
            if ($current === '') {
                $issues[] = new SiteAppHealthIssue('wrong_env', 'sync_env', $key);
            }
        }

        // A filled site-kind value can still be stale (e.g. DEAMON_SITE_NAME from before a rename). Secrets are never compared here:
        // syncing a "fixed" APP_KEY would make encrypted data unreadable.
        $envSync = app(CoolifyAppEnvSync::class);
        foreach ($siteRows as $row) {
            $current = trim((string) ($envs[$row->key] ?? ''));
            $expected = $envSync->expectedSiteValue($site, $row);
            if ($current !== '' && $expected !== null && $expected !== '' && $current !== $expected) {
                $issues[] = new SiteAppHealthIssue('wrong_env', 'sync_env', (string) $row->key);
            }
        }

        if ($site->hasAgentSecret()) {
            $secret = trim((string) ($envs['CONTROL_PLANE_AGENT_SECRET'] ?? ''));
            if ($secret === '' || $this->isPlaceholder($secret)) {
                $issues[] = new SiteAppHealthIssue('missing_env', 'inject_secret', 'CONTROL_PLANE_AGENT_SECRET');
            }
        }

        return $issues;
    }

    /**
     * Required keys + static expectations from the channel catalog (CMS `.env.production.example`).
     * Without a synced catalog the compose secrets stay required.
     *
     * @return array{0: list<string>, 1: array<string, string>, 2: list<CoolifyEnvDefault>}
     */
    private function catalogExpectations(Site $site): array
    {
        $required = [];
        $statics = [];
        $siteRows = [];

        try {
            $channel = app(CoolifyAppEnvSync::class)->channelFor($site);
            $rows = CoolifyEnvDefault::query()->forChannel($channel)->get();
        } catch (\Throwable) {
            $rows = collect();
        }

        foreach ($rows as $row) {
            if (! $row instanceof CoolifyEnvDefault) {
                continue;
            }

            if ($row->kind === CoolifyEnvKind::Generated || $row->kind === CoolifyEnvKind::Required) {
                $required[] = (string) $row->key;
            } elseif ($row->kind === CoolifyEnvKind::Site && $row->key !== 'CONTROL_PLANE_AGENT_SECRET') {
                $required[] = (string) $row->key;
                if (! $row->is_secret) {
                    $siteRows[] = $row;
                }
            } elseif ($row->kind === CoolifyEnvKind::Static && filled($row->value)) {
                $statics[(string) $row->key] = (string) $row->value;
            }
        }

        if ($required === []) {
            $required = self::COMPOSE_REQUIRED_FALLBACK;
        }

        return [array_values(array_unique($required)), $statics, $siteRows];
    }

    /**
     * @return list<SiteAppHealthIssue>
     */
    private function liveDomainIssues(Site $site, CoolifyApplication $app): array
    {
        $reconciler = app(SiteDomainReconciler::class);
        $hosts = $reconciler->customerHosts($app);
        $missing = $reconciler->missingOnCoolify($site, $hosts);
        // Docker Image: a host in `domains` is served only if the labels route it.
        if ($missing === []) {
            $missing = $reconciler->unroutedImageHosts($site, $app);
        }
        if ($missing === []) {
            return [];
        }

        return [
            new SiteAppHealthIssue('domain_unbound', 'bind_domains', $missing[0]),
        ];
    }

    /**
     * @param  iterable<int, mixed>  $envs
     * @return array<string, string>
     */
    private function envMap(iterable $envs): array
    {
        $map = [];

        foreach ($envs as $env) {
            if (! $env instanceof CoolifyEnvironmentVariable || $env->key === '' || $env->isPreview) {
                continue;
            }

            $map[$env->key] = (string) ($env->value() ?? '');
        }

        return $map;
    }

    /**
     * @param  list<SiteAppHealthIssue>  $current
     * @param  list<SiteAppHealthIssue>  $incoming
     * @return list<SiteAppHealthIssue>
     */
    private function mergeIssues(array $current, array $incoming): array
    {
        $seen = [];
        $out = [];

        foreach (array_merge($current, $incoming) as $issue) {
            $fingerprint = $issue->code.'|'.($issue->key ?? '');
            if (isset($seen[$fingerprint])) {
                continue;
            }

            $seen[$fingerprint] = true;
            $out[] = $issue;
        }

        return $out;
    }

    private function isBlank(?string $value): bool
    {
        return trim((string) $value) === '';
    }

    private function isPlaceholder(?string $value): bool
    {
        $trim = strtolower(trim((string) $value));
        if ($trim === '') {
            return true;
        }

        foreach (['change-me', 'changeme', '__her_'] as $needle) {
            if (str_starts_with($trim, $needle)) {
                return true;
            }
        }

        return false;
    }
}
