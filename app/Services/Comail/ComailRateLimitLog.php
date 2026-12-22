<?php

namespace App\Services\Comail;

use App\Models\ComailRateLimitEvent;
use App\Models\MailPackage;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Mail\PlatformNotificationCatalog;
use App\Services\Mail\PlatformOpsMailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds the domains that run into their send limit: reads mailcow's rate-limit
 * log, keeps one event per refused send and tells the operators at most once a
 * day per domain. The customer gets no mail and nothing is blocked here.
 */
class ComailRateLimitLog
{
    /** Newest log entries per read; mailcow keeps about 10,000. */
    public const READ = 1000;

    private const LAST_READ = 'comail:rate-limit-log:read-at';

    public function __construct(
        private readonly ComailRateLimits $limits,
        private readonly PlatformOpsMailer $mailer,
    ) {}

    /**
     * @return int new events
     */
    public function collect(MailcowClient $client): int
    {
        $entries = $client->rateLimitLog(self::READ);
        Cache::forever(self::LAST_READ, now()->getTimestamp());
        if ($entries === []) {
            return 0;
        }

        $domains = $this->knownDomains($entries);
        $oldest = now()->subDays(ComailRateLimitEvent::RETENTION_DAYS);
        $rows = [];
        foreach ($entries as $entry) {
            $domain = $this->domainOf($entry, $domains);
            $at = Carbon::createFromTimestamp($entry['time'], (string) config('app.timezone'));
            // Pruned events must not come back from a log that is longer than the retention.
            if ($domain === null || $entry['time'] < 1 || $at->lt($oldest)) {
                continue;
            }

            $fingerprint = hash('sha256', implode("\0", [$entry['time'], $entry['qid'], $entry['user'], $entry['from'], $entry['rl_hash'], $entry['message_id']]));
            $rows[$fingerprint] = [
                'domain' => $domain,
                'fingerprint' => $fingerprint,
                'occurred_at' => $at->min(now()),
                'created_at' => now(),
            ];
        }

        $hadEvents = ComailRateLimitEvent::query()->exists();
        $new = [];
        foreach (array_chunk($rows, 200, true) as $chunk) {
            $known = ComailRateLimitEvent::query()->whereIn('fingerprint', array_keys($chunk))->pluck('fingerprint')->all();
            $missing = array_diff_key($chunk, array_flip($known));
            if ($missing !== []) {
                // The unique fingerprint also covers two overlapping reads.
                ComailRateLimitEvent::query()->insertOrIgnore(array_values($missing));
                $new = [...$new, ...array_values($missing)];
            }
        }

        if ($hadEvents && count($entries) >= self::READ && count($new) >= self::READ) {
            Log::warning('comail.rate_limit_log_gap', ['read' => count($entries)]);
        }

        $recent = array_filter($new, static fn (array $row): bool => $row['occurred_at']->gte(now()->subDay()));
        $this->notify(array_values(array_unique(array_column($recent, 'domain'))));

        return count($new);
    }

    public static function lastReadAt(): ?Carbon
    {
        $stamp = Cache::get(self::LAST_READ);

        return is_numeric($stamp) ? Carbon::createFromTimestamp((int) $stamp, (string) config('app.timezone')) : null;
    }

    /**
     * Domains with a refused send in the last 7 days, busiest day first.
     *
     * @return Collection<int, array{domain: string, row: SiteComailDomain|null, day: int, week: int, last_at: Carbon}>
     */
    public function summary(): Collection
    {
        $counts = ComailRateLimitEvent::query()
            ->toBase()
            ->where('occurred_at', '>=', now()->subDays(7))
            ->groupBy('domain')
            ->selectRaw('domain, count(*) as hits_week, sum(case when occurred_at >= ? then 1 else 0 end) as hits_day, max(occurred_at) as last_at', [now()->subDay()])
            ->orderByDesc('hits_day')
            ->orderByDesc('hits_week')
            ->orderBy('domain')
            ->get();

        $rows = SiteComailDomain::query()
            ->with('site.mailPackage')
            ->whereIn('domain', $counts->pluck('domain')->all())
            ->get()
            ->keyBy('domain');

        return $counts->map(static fn (object $count): array => [
            'domain' => (string) $count->domain,
            'row' => $rows->get($count->domain),
            'day' => (int) $count->hits_day,
            'week' => (int) $count->hits_week,
            'last_at' => Carbon::parse((string) $count->last_at),
        ])->values();
    }

    /**
     * @param  list<string>  $domains
     */
    private function notify(array $domains): void
    {
        $rows = SiteComailDomain::query()->with('site.mailPackage')->whereIn('domain', $domains)->get();
        foreach ($rows as $row) {
            $site = $row->site;
            if (! $site instanceof Site) {
                continue;
            }

            $before = $row->rate_limit_notified_at;
            // Claimed first, so two runs never send twice.
            $claimed = SiteComailDomain::query()
                ->whereKey($row->getKey())
                ->where(fn ($query) => $query->whereNull('rate_limit_notified_at')->orWhere('rate_limit_notified_at', '<=', now()->subDay()))
                ->update(['rate_limit_notified_at' => now()]);
            if ($claimed === 0) {
                continue;
            }

            $sent = false;
            try {
                $sent = $this->mailer->send(
                    $site,
                    PlatformNotificationCatalog::COMAIL_RATE_LIMITED,
                    $row->domain.' saatlik gönderim sınırına takıldı',
                    $this->body($row, $site),
                    operatorsOnly: true,
                );
            } catch (Throwable $exception) {
                report($exception);
            }

            if (! $sent) {
                SiteComailDomain::query()->whereKey($row->getKey())->update(['rate_limit_notified_at' => $before]);
            }
        }
    }

    private function body(SiteComailDomain $row, Site $site): string
    {
        $package = MailPackage::forSite($site);
        $day = ComailRateLimitEvent::query()->where('domain', $row->domain)->where('occurred_at', '>=', now()->subDay())->count();

        return implode("\n", [
            $row->domain.' alan adından gönderilen bazı e-postalar saatlik sınır yüzünden geri çevrildi.',
            '',
            'Site: '.$site->name,
            'Paket: '.$package->name,
            'Plane’deki sınır: saatte '.$this->limits->effective($row, $package).' alıcı',
            'Son 24 saatte geri çevrilen gönderim: '.$day,
            '',
            'Müşteriye ileti gitmedi, hiçbir kutu kapatılmadı.',
            'Plane: '.route('ops.mail-packages.limit-hits'),
        ]);
    }

    /**
     * @param  list<array{time: int, from: string, user: string, rl_hash: string, qid: string, message_id: string}>  $entries
     * @return array<string, int>
     */
    private function knownDomains(array $entries): array
    {
        $domains = [];
        foreach ($entries as $entry) {
            $domains[] = ComailDirectory::domainOf(strtolower($entry['from']));
            $domains[] = ComailDirectory::domainOf(strtolower($entry['user']));
        }

        return array_flip(SiteComailDomain::query()->whereIn('domain', array_values(array_unique(array_filter($domains))))->pluck('domain')->all());
    }

    /**
     * mailcow counts per envelope-sender domain; the signed-in mailbox names the
     * customer when it sent with a domain Plane does not know.
     *
     * @param  array{time: int, from: string, user: string, rl_hash: string, qid: string, message_id: string}  $entry
     * @param  array<string, int>  $known
     */
    private function domainOf(array $entry, array $known): ?string
    {
        $candidates = array_values(array_filter(
            [ComailDirectory::domainOf(strtolower($entry['from'])), ComailDirectory::domainOf(strtolower($entry['user']))],
            static fn (string $domain): bool => strlen($domain) <= 253 && preg_match('/\A[a-z0-9.-]+\.[a-z0-9-]+\z/', $domain) === 1,
        ));
        foreach ($candidates as $domain) {
            if (isset($known[$domain])) {
                return $domain;
            }
        }

        return $candidates[0] ?? null;
    }
}
