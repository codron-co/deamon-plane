<?php

namespace App\Services\AutomationMarket;

use App\Models\AutomationMarketInstall;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketReport;
use App\Models\AutomationMarketSite;
use App\Models\AutomationMarketVersion;
use App\Models\Site;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The market as a customer site uses it: browse, publish, update, withdraw, count an
 * install, report. Writes of one site run one after the other (row lock on its
 * automation_market_sites row), so two requests at once cannot pass a limit together.
 */
final class AutomationMarket
{
    public const MAX_LISTINGS_PER_SITE = 50;

    public const MAX_PUBLISHES_PER_DAY = 10;

    public const MAX_REPORTS_PER_DAY = 20;

    public const MAX_PER_PAGE = 48;

    /** What the CMS reads of a site's own listings. */
    public const MAX_OWN = 200;

    public function __construct(private readonly MarketGraphChecker $checker) {}

    /**
     * @param  array{q: string, category: string, badge: string, sort: string, page: int, per_page: int}  $filters  already checked
     * @return LengthAwarePaginator<int, AutomationMarketListing>
     */
    public function published(array $filters): LengthAwarePaginator
    {
        $query = AutomationMarketListing::query()
            ->with('marketSite')
            ->withStatus('published')
            ->withBadge($filters['badge'])
            ->matching($filters['q']);
        if ($filters['category'] !== '') {
            $query->where('category', $filters['category']);
        }
        if ($filters['sort'] === 'popular') {
            $query->orderByDesc('installs');
        }

        return $query->orderByDesc('published_at')->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
    }

    /**
     * @return Collection<int, AutomationMarketListing>
     */
    public function ownedBy(Site $site): Collection
    {
        return AutomationMarketListing::query()
            ->with('marketSite')
            ->where('site_id', $site->id)
            // Old withdrawn rows must not push out what is on show.
            ->orderByRaw('withdrawn_at is not null')
            ->orderByDesc('version_published_at')
            ->orderByDesc('id')
            ->limit(self::MAX_OWN)
            ->get();
    }

    /** A published listing, or the site's own in any state. */
    public function visible(Site $site, string $id): AutomationMarketListing
    {
        $listing = AutomationMarketListing::query()->with('marketSite')->find($this->key($id));
        if ($listing === null || ($listing->status() !== 'published' && $listing->site_id !== $site->id)) {
            throw MarketException::notFound();
        }

        return $listing;
    }

    /**
     * @return array{listing: AutomationMarketListing, created: bool}
     */
    public function publish(Site $site, string $body): array
    {
        AutomationMarketSite::ensure((string) $site->id);

        return DB::transaction(function () use ($site, $body): array {
            $publisher = $this->publisher($site);
            $submission = MarketSubmission::fromJson($body, $publisher->is_official, $this->checker);

            $this->assertNotHidden($site, $submission);

            // The same content again: a retried request gets the record it already made.
            $hash = $submission->hash();
            $twin = AutomationMarketListing::query()
                ->where('site_id', $site->id)
                ->whereNull('withdrawn_at')
                ->whereHas('versions', static fn ($versions) => $versions->where('content_hash', $hash)
                    ->whereColumn('automation_market_versions.version', 'automation_market_listings.version'))
                ->first();
            if ($twin !== null) {
                return ['listing' => $twin, 'created' => false];
            }

            $this->assertRoom($site);
            $this->assertDailyQuota($site);

            $listing = new AutomationMarketListing;
            $listing->forceFill([
                ...$submission->columns(),
                'site_id' => $site->id,
                'trigger_key' => $submission->trigger,
                'actions' => $submission->actions,
                'version' => 1,
                'installs' => 0,
                'published_at' => now(),
                'version_published_at' => now(),
            ])->save();
            $this->storeVersion($listing, $submission, $hash);

            return ['listing' => $listing, 'created' => true];
        }, 3);
    }

    /**
     * @return array{listing: AutomationMarketListing, changed: bool}
     */
    public function update(Site $site, string $id, string $body): array
    {
        $listing = $this->owned($site, $id);
        AutomationMarketSite::ensure((string) $site->id);

        return DB::transaction(function () use ($site, $listing, $body): array {
            // The lock comes first: a plain read before it would fix an older snapshot for the quota counts.
            $publisher = $this->publisher($site);
            // Read again under the lock: the version number must be the latest one.
            $listing = AutomationMarketListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $submission = MarketSubmission::fromJson($body, $publisher->is_official, $this->checker);
            $hash = $submission->hash();
            // The hidden listing itself may be corrected, it stays hidden. Another one may not take its flow over.
            if ($listing->hidden_at === null) {
                $this->assertNotHidden($site, $submission);
            }

            if ($listing->withdrawn_at !== null) {
                $this->assertRoom($site);
            }
            $changed = $listing->currentVersion()?->content_hash !== $hash;
            if ($changed) {
                $this->assertDailyQuota($site);
                $listing->forceFill([
                    ...$submission->columns(),
                    'trigger_key' => $submission->trigger,
                    'actions' => $submission->actions,
                    // verified_version stays behind: the badge belongs to the version that was checked.
                    'version' => $listing->version + 1,
                    'version_published_at' => now(),
                ]);
                $this->storeVersion($listing, $submission, $hash);
            }
            $listing->forceFill(['withdrawn_at' => null])->save();

            return ['listing' => $listing, 'changed' => $changed];
        }, 3);
    }

    /**
     * @return array{listing: AutomationMarketListing, changed: bool}
     */
    public function withdraw(Site $site, string $id): array
    {
        $listing = $this->owned($site, $id);
        $changed = AutomationMarketListing::query()->whereKey($listing->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]) === 1;

        return ['listing' => $listing->refresh(), 'changed' => $changed];
    }

    /** Counted once per site; the publisher's own copy is not counted. */
    public function installed(Site $site, string $id, int $version): AutomationMarketListing
    {
        $listing = $this->visible($site, $id);
        if ($version < 1 || $version > $listing->version) {
            throw MarketException::validation(['Sürüm geçersiz.']);
        }
        if ($listing->site_id === $site->id) {
            return $listing;
        }

        DB::transaction(static function () use ($listing, $site, $version): void {
            // Before the insert: its foreign key would take a shared lock that parallel installs cannot upgrade.
            AutomationMarketListing::query()->whereKey($listing->id)->lockForUpdate()->value('id');
            $new = AutomationMarketInstall::query()->insertOrIgnore([
                'listing_id' => $listing->id,
                'site_id' => $site->id,
                'version' => $version,
                'created_at' => now(),
            ]);
            if ($new === 1) {
                AutomationMarketListing::query()->whereKey($listing->id)->toBase()->increment('installs');
            }
        }, 3);

        return $listing->refresh();
    }

    /** One open report per site and listing; a second one changes nothing. */
    public function report(Site $site, string $id, string $reason, string $note): bool
    {
        $listing = $this->visible($site, $id);
        if ($listing->site_id === $site->id) {
            throw MarketException::validation(['Kendi yayınınızı bildiremezsiniz.']);
        }

        AutomationMarketSite::ensure((string) $site->id);

        return DB::transaction(static function () use ($site, $listing, $reason, $note): bool {
            AutomationMarketSite::lockFor((string) $site->id);
            $openKey = $listing->id.':'.$site->id;
            if (AutomationMarketReport::query()->where('open_key', $openKey)->exists()) {
                return false;
            }
            if (AutomationMarketReport::query()->where('site_id', $site->id)->where('created_at', '>', now()->subDay())->count() >= self::MAX_REPORTS_PER_DAY) {
                throw MarketException::rateLimited('Bugün çok fazla bildirim gönderildi. Yarın yeniden deneyin.');
            }

            return AutomationMarketReport::query()->insertOrIgnore([
                'listing_id' => $listing->id,
                'site_id' => $site->id,
                'version' => $listing->version,
                'reason' => $reason,
                'note' => $note !== '' ? $note : null,
                'open_key' => $openKey,
                'created_at' => now(),
                'updated_at' => now(),
            ]) === 1;
        }, 3);
    }

    /**
     * The publishing site is being deleted for good. A listing on its verified version stays
     * without an owner, because an operator vouched for it and other sites use it; the rest is
     * withdrawn, since nobody is left to fix it. Copies on other sites are theirs either way.
     */
    public function siteIsGoing(Site $site): void
    {
        AutomationMarketListing::query()
            ->where('site_id', $site->id)
            ->whereNull('withdrawn_at')
            ->where(static fn ($query) => $query->whereNull('verified_version')->orWhereColumn('verified_version', '!=', 'version'))
            ->update(['withdrawn_at' => now()]);
    }

    private function owned(Site $site, string $id): AutomationMarketListing
    {
        $listing = AutomationMarketListing::query()->find($this->key($id));
        if ($listing === null) {
            throw MarketException::notFound();
        }
        if ($listing->site_id !== $site->id) {
            Log::notice('automation_market.foreign_listing', ['site_id' => $site->id, 'listing_id' => $listing->id]);

            throw MarketException::notFound();
        }

        return $listing;
    }

    private function key(string $id): string
    {
        return Str::isUlid($id) ? strtolower($id) : '';
    }

    private function publisher(Site $site): AutomationMarketSite
    {
        $publisher = AutomationMarketSite::lockFor((string) $site->id);
        if ($publisher->isBlocked()) {
            throw MarketException::forbidden('Sitenizin pazarda yayın yapması durduruldu. Bilgi için destek ekibine yazın.');
        }

        return $publisher;
    }

    /** A flow an operator hid does not come back under another name, whichever of its versions is sent. */
    private function assertNotHidden(Site $site, MarketSubmission $submission): void
    {
        $hidden = AutomationMarketListing::query()
            ->where('site_id', $site->id)
            ->whereNotNull('hidden_at')
            ->whereHas('versions', static fn ($versions) => $versions->where('graph_hash', $submission->graphHash))
            ->exists();
        if ($hidden) {
            throw MarketException::forbidden('Bu otomasyon pazardan gizlendi, yeniden yayınlanamaz.');
        }
    }

    private function assertRoom(Site $site): void
    {
        $live = AutomationMarketListing::query()->where('site_id', $site->id)->whereNull('withdrawn_at')->count();
        if ($live >= self::MAX_LISTINGS_PER_SITE) {
            throw MarketException::limitReached(self::MAX_LISTINGS_PER_SITE);
        }
    }

    private function assertDailyQuota(Site $site): void
    {
        $today = AutomationMarketVersion::query()->where('site_id', $site->id)->where('created_at', '>', now()->subDay())->count();
        if ($today >= self::MAX_PUBLISHES_PER_DAY) {
            throw MarketException::rateLimited('Günde en çok '.self::MAX_PUBLISHES_PER_DAY.' yayın ya da güncelleme yapılabilir. Yarın yeniden deneyin.');
        }
    }

    private function storeVersion(AutomationMarketListing $listing, MarketSubmission $submission, string $hash): void
    {
        $version = new AutomationMarketVersion;
        $version->forceFill([
            ...$submission->columns(),
            'listing_id' => $listing->id,
            'site_id' => $listing->site_id,
            'version' => $listing->version,
            'graph' => $submission->graph,
            'content_hash' => $hash,
            'graph_hash' => $submission->graphHash,
        ])->save();
    }
}
