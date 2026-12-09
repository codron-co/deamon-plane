<?php

namespace App\Mcp\Tools;

use App\Enums\ThemeInstallationStatus;
use App\Mcp\McpContext;
use App\Mcp\McpException;
use App\Mcp\McpModels;
use App\Mcp\McpTool;
use App\Mcp\OpsRouteInvoker;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\SiteThemeInstallation;
use App\Services\Agent\ControlPlaneAgentContract;

/**
 * Update one theme on every site whose active install is behind the catalog.
 * Dry run by default: the agent shows the list, the user agrees, then it runs.
 */
class UpdateThemeFleetTool implements McpTool
{
    public function name(): string
    {
        return 'update_theme_fleet';
    }

    public function description(): string
    {
        return 'Update a theme to the catalog\'s latest version on every site whose active install is behind (or only `sites`). Dry run unless `dry_run: false`. Update the `test` site first with update_theme, check it, then run this. Each site queues its own theme update job; a site whose CMS answers theme_sync_locked is reported `status: will_retry` and its job retries by itself (every 60 s, at most 10 times).';
    }

    public function ability(): string
    {
        return McpToken::ABILITY_WRITE;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'theme_id' => ['type' => 'string'],
                'sites' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only these sites.'],
                'exclude' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Skip these sites.'],
                'dry_run' => ['type' => 'boolean', 'default' => true],
            ],
            'required' => ['theme_id'],
            'additionalProperties' => false,
        ];
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $theme = McpModels::theme($arguments['theme_id'] ?? '');
        $only = collect((array) ($arguments['sites'] ?? []))->map(fn ($ref) => McpModels::site($ref)->id)->all();
        $exclude = collect((array) ($arguments['exclude'] ?? []))->map(fn ($ref) => McpModels::site($ref)->id)->all();
        $dryRun = (bool) ($arguments['dry_run'] ?? true);

        if (! $dryRun && $only === [] && ! $context->token->can(McpToken::ABILITY_DANGER)) {
            throw new McpException('Updating every site needs a token with the danger ability. Pass `sites` to choose them.', 'forbidden');
        }

        $installations = SiteThemeInstallation::query()
            ->with(['site', 'theme'])
            ->where('site_theme_installations.theme_id', $theme->id)
            ->behindCatalog()
            ->when($only !== [], fn ($query) => $query->whereIn('site_id', $only))
            ->when($exclude !== [], fn ($query) => $query->whereNotIn('site_id', $exclude))
            ->get()
            ->filter(fn (SiteThemeInstallation $row): bool => $row->site !== null)
            ->values();

        $rows = [];
        foreach ($installations as $installation) {
            $row = [
                'site' => $installation->site->slug,
                'from' => $installation->pinned_sha ? substr((string) $installation->pinned_sha, 0, 7) : null,
                'to' => substr((string) $theme->latest_sha, 0, 7),
            ];

            if (! $dryRun) {
                $result = app(OpsRouteInvoker::class)->invoke(
                    'ops.sites.themes.update',
                    ['site' => $installation->site, 'installation' => $installation],
                    [],
                    $context->user,
                    $context->ip,
                );
                $row['ok'] = $result['ok'];
                $row['message'] = $result['message'];
                $row['status'] = $result['ok'] ? 'queued' : 'failed';

                if ($result['ok'] && $this->waitingOnSyncLock($installation)) {
                    $row['status'] = 'will_retry';
                    $row['message'] = (string) __('agent.theme.sync_locked_will_retry', [
                        'seconds' => ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS,
                        'retries' => ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES,
                    ]);
                }
            }

            $rows[] = $row;
        }

        return [
            'theme_id' => $theme->theme_id,
            'latest_tag' => $theme->latest_tag,
            'dry_run' => $dryRun,
            'count' => count($rows),
            'sites' => $rows,
            'next' => $dryRun && $rows !== []
                ? 'Show the user this list; after they agree call again with dry_run: false.'
                : null,
        ];
    }

    /**
     * The site's update job met CMS 409 theme_sync_locked and released itself for
     * a later attempt (or was already waiting from an earlier run): the row is still
     * mid-update and its latest theme audit is the update's lock. A sync queue runs
     * the job inline; on an async queue the job has not run when this answers, so
     * the first fleet run shows `queued` and `will_retry` appears from the next run
     * (or in list_site_activity) while the job waits.
     */
    private function waitingOnSyncLock(SiteThemeInstallation $installation): bool
    {
        $installation->refresh();
        if (! in_array($installation->status, [ThemeInstallationStatus::Installing, ThemeInstallationStatus::Updating], true)) {
            return false;
        }

        $latest = $installation->site?->auditLogs()
            ->where('action', 'like', 'theme.%')
            ->where('after->theme_id', $installation->theme?->theme_id)
            // As long as an update job may still be waiting (its unique lock).
            ->where('created_at', '>=', now()->subSeconds(2400))
            ->latest('id')
            ->first(['action', 'after']);

        return $latest instanceof AuditLog
            && $latest->action === 'theme.sync_locked'
            && ($latest->after['operation'] ?? null) === 'update';
    }
}
