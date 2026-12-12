<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An automation one site shares with the others. The row carries the texts of the
 * current version; every version, with its graph, is in automation_market_versions.
 *
 * @property string $id
 * @property string|null $site_id
 * @property string $name
 * @property string $summary
 * @property string $description
 * @property string $category
 * @property string $publisher
 * @property string $cms_version
 * @property list<string> $modules
 * @property string $trigger_key
 * @property list<string> $actions
 * @property int $version
 * @property int|null $verified_version
 * @property Carbon|null $verified_at
 * @property int $installs
 * @property Carbon $published_at
 * @property Carbon $version_published_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $hidden_at
 * @property string|null $hidden_reason
 * @property int|null $open_reports_count
 * @property-read Site|null $site
 * @property-read AutomationMarketSite|null $marketSite
 * @property-read User|null $verifier
 * @property-read User|null $hider
 */
class AutomationMarketListing extends Model
{
    use HasUlids;

    public const CATEGORIES = ['sales', 'marketing', 'stock', 'forms', 'data', 'other'];

    public const BADGES = ['official', 'verified', 'community'];

    public const STATUSES = ['published', 'withdrawn', 'hidden'];

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'modules' => 'array',
            'actions' => 'array',
            'version' => 'integer',
            'verified_version' => 'integer',
            'installs' => 'integer',
            'verified_at' => 'datetime',
            'published_at' => 'datetime',
            'version_published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /**
     * @return BelongsTo<AutomationMarketSite, $this>
     */
    public function marketSite(): BelongsTo
    {
        return $this->belongsTo(AutomationMarketSite::class, 'site_id', 'site_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function hider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_by');
    }

    /**
     * @return HasMany<AutomationMarketVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(AutomationMarketVersion::class, 'listing_id')->orderByDesc('version');
    }

    /**
     * @return HasMany<AutomationMarketReport, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(AutomationMarketReport::class, 'listing_id');
    }

    /** Hiding wins over the publisher's own withdrawal, so withdraw + update cannot undo it. */
    public function status(): string
    {
        return match (true) {
            $this->hidden_at !== null => 'hidden',
            $this->withdrawn_at !== null => 'withdrawn',
            default => 'published',
        };
    }

    public function badge(): string
    {
        return match (true) {
            $this->marketSite?->is_official === true => 'official',
            $this->isVerified() => 'verified',
            default => 'community',
        };
    }

    /** The version on show is the one an operator looked at. */
    public function isVerified(): bool
    {
        return $this->verified_version !== null && $this->verified_version === $this->version;
    }

    public function currentVersion(): ?AutomationMarketVersion
    {
        return AutomationMarketVersion::query()->where('listing_id', $this->id)->where('version', $this->version)->first();
    }

    /**
     * @param  Builder<AutomationMarketListing>  $query
     * @return Builder<AutomationMarketListing>
     */
    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'hidden' => $query->whereNotNull('hidden_at'),
            'withdrawn' => $query->whereNull('hidden_at')->whereNotNull('withdrawn_at'),
            'published' => $query->whereNull('hidden_at')->whereNull('withdrawn_at'),
            default => $query,
        };
    }

    /**
     * @param  Builder<AutomationMarketListing>  $query
     * @return Builder<AutomationMarketListing>
     */
    public function scopeWithBadge(Builder $query, string $badge): Builder
    {
        $official = static fn (Builder $site): Builder => $site->where('is_official', true);

        return match ($badge) {
            'official' => $query->whereHas('marketSite', $official),
            'verified' => $query->whereDoesntHave('marketSite', $official)->whereColumn('verified_version', 'version'),
            'community' => $query->whereDoesntHave('marketSite', $official)
                ->where(static fn (Builder $inner): Builder => $inner->whereNull('verified_version')->orWhereColumn('verified_version', '!=', 'version')),
            default => $query,
        };
    }

    /**
     * Every word must appear in one of the visible texts.
     *
     * @param  Builder<AutomationMarketListing>  $query
     * @param  list<string>  $columns
     * @return Builder<AutomationMarketListing>
     */
    public function scopeMatching(Builder $query, string $search, array $columns = ['name', 'summary', 'publisher', 'description']): Builder
    {
        $words = array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
        foreach ($words as $word) {
            $term = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(static function (Builder $inner) use ($columns, $term): void {
                foreach ($columns as $column) {
                    $inner->orWhereRaw($inner->getQuery()->getGrammar()->wrap($column)." like ? escape '!'", [$term]);
                }
            });
        }

        return $query;
    }
}
