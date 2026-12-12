<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\BotShield\BotShieldMode;
use App\Services\BotShield\BotShieldResult;
use App\Services\BotShield\BotShieldSwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Sleep;

/**
 * Fleet switch of the CMS bot shield. Pushes inline, one site after another, so the
 * operator sees each outcome and the exit code tells whether every site took it.
 */
class BotShieldModeCommand extends Command
{
    protected $signature = 'bot-shield:mode
        {mode : off, observe, enforce or auto (auto = back to the site owner\'s own setting)}
        {--site= : One site, by slug or id}
        {--all : Every live site, in small groups}
        {--dry-run : List the sites without calling or changing any}';

    protected $description = 'Turn the CMS bot shield off, to observe only, or on for one site or every live site';

    public function handle(BotShieldSwitch $switch): int
    {
        $mode = BotShieldMode::tryFrom(strtolower(trim((string) $this->argument('mode'))));
        if ($mode === null) {
            $this->error('Mode must be one of: '.implode(', ', BotShieldMode::values()).'.');

            return self::INVALID;
        }

        $slug = trim((string) $this->option('site'));
        $all = (bool) $this->option('all');
        if (($slug !== '') === $all) {
            $this->error('Give either --site=<slug> or --all.');

            return self::INVALID;
        }

        $sites = $all
            ? BotShieldSwitch::liveSites()->get()
            : Site::query()->where('slug', strtolower($slug))->orWhere('id', $slug)->get();
        if ($sites->isEmpty()) {
            $this->error($all ? 'No live site.' : "Site `{$slug}` not found.");

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->table(['Site', 'Requested now', 'Would request'], $sites->map(fn (Site $site): array => [
                $site->slug,
                $site->getAttribute('bot_shield_mode') ?? '-',
                $site->hasAgentSecret() ? $mode->value : 'skipped: no agent secret',
            ])->all());
            $this->info('Dry run: '.$sites->count().' site(s), nothing sent.');

            return self::SUCCESS;
        }

        return $this->push($switch, $mode, $sites, $all);
    }

    /**
     * @param  Collection<int, Site>  $sites
     */
    private function push(BotShieldSwitch $switch, BotShieldMode $mode, Collection $sites, bool $all): int
    {
        $rows = [];
        $counts = ['ok' => 0, 'not in this version' => 0, 'skipped' => 0, 'FAILED' => 0];

        foreach ($sites->values() as $index => $site) {
            if ($index > 0 && $index % BotShieldSwitch::batchSize() === 0 && BotShieldSwitch::batchPauseSeconds() > 0) {
                Sleep::for(BotShieldSwitch::batchPauseSeconds())->seconds();
            }

            // In a fleet run a site without an agent was never reachable from Plane; say so, do not fail the run.
            $skip = $all && ! $site->hasAgentSecret();
            $before = $site->getAttribute('bot_shield_mode');
            $result = $skip ? BotShieldResult::failure('no_agent_secret') : $switch->apply($site, $mode);
            $outcome = match (true) {
                $skip => 'skipped',
                $result->ok => 'ok',
                $result->unsupported() => 'not in this version',
                default => 'FAILED',
            };
            $counts[$outcome]++;

            if (! $skip) {
                $site->auditLogs()->create([
                    'actor_user_id' => null,
                    'action' => $result->ok ? 'site.bot_shield.mode_changed' : 'site.bot_shield.mode_failed',
                    'before' => ['mode' => $before],
                    'after' => ['mode' => $mode->value, 'effective_mode' => $result->state['effective_mode'] ?? null, 'error' => $result->error, 'source' => 'cli'],
                ]);
            }

            $rows[] = [$site->slug, $outcome, $result->state['effective_mode'] ?? '-', $result->error ?? $result->state['apply_error'] ?? ''];
            $this->line(($index + 1).'/'.$sites->count().' '.$site->slug.': '.$outcome);
        }

        $this->table(['Site', 'Result', 'Effective mode', 'Detail'], $rows);
        $summary = $mode->value.': '.implode(', ', array_map(static fn (string $name, int $count): string => $count.' '.$name, array_keys($counts), $counts)).'.';

        if ($counts['FAILED'] > 0) {
            $this->error($summary);

            return self::FAILURE;
        }
        $this->info($summary);

        return self::SUCCESS;
    }
}
