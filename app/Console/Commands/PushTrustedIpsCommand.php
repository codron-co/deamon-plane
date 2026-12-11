<?php

namespace App\Console\Commands;

use App\Jobs\DispatchTrustedIpsPushJob;
use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Services\TrustedIps\SiteTrustedIpsAgent;
use App\Services\TrustedIps\TrustedAgentIpState;
use Illuminate\Console\Command;

/**
 * Pushes the platform trusted agent IP list: one site now (--site), or queues
 * every live site (spaced out, same as saving the list in the panel).
 */
class PushTrustedIpsCommand extends Command
{
    protected $signature = 'ops:trusted-ips-push
        {--site= : Site slug or id (pushes now and prints the result)}';

    protected $description = 'Push the trusted agent IP list to one site or queue it for every live site';

    public function handle(SiteTrustedIpsAgent $agent): int
    {
        $setting = TrustedAgentIpSetting::current();
        if (! $setting->exists) {
            $this->error('No trusted agent IP list saved yet.');

            return self::FAILURE;
        }

        $slug = trim((string) $this->option('site'));
        if ($slug === '') {
            DispatchTrustedIpsPushJob::dispatch();
            $this->info('Queued a push of '.count($setting->ips()).' IP(s) to every live site.');

            return self::SUCCESS;
        }

        $site = Site::query()->where('slug', strtolower($slug))->orWhere('id', $slug)->first();
        if (! $site instanceof Site) {
            $this->error("Site `{$slug}` not found.");

            return self::FAILURE;
        }

        $ok = $agent->push($site, ignoreCapability: true);
        if ($ok === null) {
            $this->error($site->slug.': another push for this site is running; try again in a minute.');

            return self::FAILURE;
        }
        $site->refresh();
        $state = TrustedAgentIpState::forSite($site, $setting);

        if (! $ok) {
            $this->error($site->slug.': '.$state.' ('.$site->getAttribute('trusted_ips_push_error').')');

            return self::FAILURE;
        }

        $this->info($site->slug.': '.$state);

        return self::SUCCESS;
    }
}
