<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A site's scraping credit wallet (one per site). Monthly buckets reset at
 * period_end: free credits + free places (every site) and the package credits.
 * Add-on packs live in scraper_credit_packs. Every change is a ledger row.
 *
 * @property string $id
 * @property string $site_id
 * @property string $package
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property Carbon|null $free_period_start Period key of the free buckets (only a monthly renewal moves it)
 * @property int $package_credits_left
 * @property int $free_credits_left
 * @property int $free_places_left
 */
class ScraperWallet extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'site_id',
        'package',
        'period_start',
        'period_end',
        'free_period_start',
        'package_credits_left',
        'free_credits_left',
        'free_places_left',
        'settings_pushed_at',
        'settings_push_failed_at',
        'settings_push_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'free_period_start' => 'datetime',
            'package_credits_left' => 'integer',
            'free_credits_left' => 'integer',
            'free_places_left' => 'integer',
            'settings_pushed_at' => 'datetime',
            'settings_push_failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return HasMany<ScraperCreditPack, $this>
     */
    public function packs(): HasMany
    {
        return $this->hasMany(ScraperCreditPack::class);
    }

    /**
     * @return HasMany<ScraperReservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(ScraperReservation::class);
    }

    /**
     * @return HasMany<ScraperLedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(ScraperLedgerEntry::class);
    }

    /**
     * Unexpired add-on packs with credits left, soonest-expiring first (consumption order).
     *
     * @return HasMany<ScraperCreditPack, $this>
     */
    public function activePacksQuery(): HasMany
    {
        return $this->packs()
            ->where('credits_left', '>', 0)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->orderBy('id');
    }

    public function packCreditsLeft(): int
    {
        return (int) $this->activePacksQuery()->sum('credits_left');
    }

    public function creditsLeft(): int
    {
        return $this->free_credits_left + $this->package_credits_left + $this->packCreditsLeft();
    }

    public function pushState(): string
    {
        return match (true) {
            $this->settings_push_failed_at !== null
                && ($this->settings_pushed_at === null || $this->settings_push_failed_at->greaterThan($this->settings_pushed_at)) => 'failed',
            $this->settings_pushed_at !== null => 'ok',
            default => 'never',
        };
    }
}
