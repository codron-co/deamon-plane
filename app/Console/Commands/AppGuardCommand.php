<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Coolify\CoolifyAppGuard;
use App\Services\Coolify\SharedApplicationException;
use Illuminate\Console\Command;

/**
 * The same question CoolifyClient asks, for host scripts (tools/ops) that stop
 * containers, rewrite Coolify files or drop schemas themselves.
 *
 * Exit 0 only when exactly one site depends on the application.
 */
class AppGuardCommand extends Command
{
    protected $signature = 'ops:app-guard {site : site slug, id, primary domain or Coolify app uuid}';

    protected $description = 'Check that a site has its own Coolify application before a host script touches it';

    public function handle(CoolifyAppGuard $guard): int
    {
        $needle = trim((string) $this->argument('site'));

        try {
            $guard->assertApplication($needle);

            $sites = Site::withTrashed()
                ->where(static fn ($query) => $query
                    ->where('slug', $needle)
                    ->orWhere('id', $needle)
                    ->orWhere('primary_domain', strtolower($needle))
                    ->orWhere('coolify_app_uuid', $needle))
                ->get();

            if ($needle === '' || $sites->count() !== 1) {
                $this->error('APP_GUARD=refused '.($sites->isEmpty() ? 'Site not found.' : 'More than one site matches.'));

                return self::FAILURE;
            }

            $site = $sites->firstOrFail();
            $guard->assertSite($site);
        } catch (SharedApplicationException $exception) {
            $this->error('APP_GUARD=refused '.$exception->getMessage());

            return self::FAILURE;
        }

        if (blank($site->coolify_app_uuid)) {
            $this->error('APP_GUARD=refused Site has no Coolify application.');

            return self::FAILURE;
        }

        $this->line('APP_GUARD=ok');

        return self::SUCCESS;
    }
}
