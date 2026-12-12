<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Sites\ThemeDataVolume;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Persistent theme-data volume on existing sites (docs/runbooks/theme-data-volume.md).
 *
 *   status  volume on the Coolify app, mounted or not, where the active theme's package is
 *   attach  add the volume where it is missing (mounted by the next deploy; never deploys)
 *   fill    put the packages back now (normally the health poll does it once it is mounted)
 *
 * attach and fill only print the plan unless --apply is given. Safe to run again.
 */
class ThemeDataVolumeCommand extends Command
{
    private const ACTIONS = ['status', 'attach', 'fill'];

    protected $signature = 'ops:theme-data-volume
        {action : status|attach|fill}
        {site? : site slug, id, primary domain or Coolify app uuid}
        {--all : every live site with a Coolify app}
        {--channel= : with --all, only this channel (alpha|beta|main)}
        {--apply : write (default is a dry run)}';

    protected $description = 'Add the persistent theme-data volume to existing sites; it is filled once mounted (dry run unless --apply)';

    public function handle(ThemeDataVolume $volume): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, self::ACTIONS, true)) {
            $this->error('Unknown action: '.$action);

            return self::INVALID;
        }

        $needle = trim((string) $this->argument('site'));
        if (($needle === '') === ! $this->option('all')) {
            $this->error('Give one site or --all.');

            return self::INVALID;
        }

        $sites = $this->resolveSites($needle);
        if ($sites->isEmpty()) {
            $this->error('No matching site with a Coolify app.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $counts = [];
        $failed = false;

        foreach ($sites as $site) {
            // One unreachable app must not stop the rest of the fleet.
            try {
                [$key, $text] = match ($action) {
                    'status' => $this->status($site, $volume),
                    'attach' => $this->attach($site, $volume, $apply),
                    'fill' => $this->fill($site, $volume, $apply),
                };
            } catch (Throwable $exception) {
                [$key, $text] = ['error', $exception->getMessage()];
            }

            $failed = $failed || in_array($key, ['error', ThemeDataVolume::FAILED], true);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $this->line(sprintf('%-24s %-12s %s', $site->slug, $key, $text));
        }

        ksort($counts);
        $this->newLine();
        $this->info($sites->count().' site(s): '.implode(', ', array_map(
            static fn (string $key, int $count): string => $key.' '.$count,
            array_keys($counts),
            $counts,
        )));
        if ($action !== 'status' && ! $apply) {
            $this->comment('Dry run; nothing was changed. Add --apply to write.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function status(Site $site, ThemeDataVolume $volume): array
    {
        $reported = $site->reportedThemeData();
        $package = $reported['package'] ?? null;

        $parts = [
            'mounted='.($reported === null ? '?' : ($reported['mounted'] ? 'yes' : 'no')),
            'theme='.($site->last_health_payload['active_theme_id'] ?? '-'),
            'package='.($package ?? '-').($package === 'missing' ? ' (no git copy: needs a data ZIP upload)' : ''),
        ];
        if ($site->theme_data_fill_pending_at !== null) {
            $parts[] = 'fill pending since '.$site->theme_data_fill_pending_at->format('Y-m-d H:i');
        } elseif ($site->theme_data_filled_at !== null) {
            $parts[] = 'filled '.$site->theme_data_filled_at->format('Y-m-d H:i');
        }
        if (filled($site->theme_data_fill_error)) {
            $parts[] = '! '.$site->theme_data_fill_error;
        }

        return [$volume->state($site), implode('  ', $parts)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function attach(Site $site, ThemeDataVolume $volume, bool $apply): array
    {
        $outcome = $volume->attach($site, $apply);
        $compose = $outcome['state'] === ThemeDataVolume::COMPOSE;

        return match (true) {
            $outcome['add'] => $apply
                ? ['added', 'mounted by the next deploy, filled by the health poll after it']
                : ['would_add', ThemeDataVolume::VOLUME.' -> '.ThemeDataVolume::mountPath()],
            $outcome['mark'] => [
                $apply ? 'marked' : 'would_mark',
                ($compose ? 'compose app: volume comes with docker-compose.coolify.yml' : 'volume is already there')
                    .'; the fill '.($apply ? 'is' : 'would be').' queued once the site reports it mounted',
            ],
            $outcome['state'] === ThemeDataVolume::CMS_TOO_OLD => ['cms_too_old', 'skipped: deploy an image that reports theme_data in health first'],
            default => [$outcome['state'], 'nothing to do'],
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function fill(Site $site, ThemeDataVolume $volume, bool $apply): array
    {
        if (! $apply) {
            $reported = $site->reportedThemeData();

            return match (true) {
                $reported === null => [ThemeDataVolume::CMS_TOO_OLD, 'health has no theme_data'],
                ! $reported['mounted'] => [ThemeDataVolume::NOT_MOUNTED, 'waits for the next deploy'],
                default => ['would_fill', 'active package now: '.($reported['package'] ?? '-')],
            };
        }

        $outcome = $volume->fill($site);

        return [
            $outcome['no_source'] !== [] && $outcome['result'] === ThemeDataVolume::FILLED ? 'no_source' : $outcome['result'],
            $outcome['error'] ?? ('ok: '.(implode(', ', $outcome['filled']) ?: 'no theme with a package')),
        ];
    }

    /**
     * @return Collection<int, Site>
     */
    private function resolveSites(string $needle): Collection
    {
        $query = ThemeDataVolume::sites();

        if ($needle !== '') {
            return $query->where(static fn ($site) => $site
                ->where('slug', strtolower($needle))
                ->orWhere('id', $needle)
                ->orWhere('primary_domain', strtolower($needle))
                ->orWhere('coolify_app_uuid', $needle))->get();
        }

        $channel = strtolower(trim((string) $this->option('channel')));

        return $query
            ->when($channel !== '', static fn ($sites) => $sites->where('channel', $channel))
            // fill --all: only the sites that still wait for it.
            ->when($this->argument('action') === 'fill', static fn ($sites) => $sites->whereNotNull('theme_data_fill_pending_at'))
            ->get();
    }
}
