<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What Plane knows about a site as a market publisher, and the state of the market
 * address pushed to its CMS. A site without a row is an ordinary publisher.
 *
 * @property string $site_id
 * @property bool $is_official
 * @property Carbon|null $publish_blocked_at
 * @property string|null $publish_block_reason
 * @property string|null $configured_hash
 * @property Carbon|null $configured_at
 * @property Carbon|null $configure_failed_at
 * @property string|null $configure_error
 * @property-read Site|null $site
 */
class AutomationMarketSite extends Model
{
    protected $primaryKey = 'site_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = ['site_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_official' => 'boolean',
            'publish_blocked_at' => 'datetime',
            'configured_at' => 'datetime',
            'configure_failed_at' => 'datetime',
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
     * Makes sure the row exists. Call it before the transaction that locks the row: inserting a
     * duplicate inside takes a shared lock, and two requests upgrading it deadlock on MySQL.
     */
    public static function ensure(string $siteId): void
    {
        if (! static::query()->whereKey($siteId)->exists()) {
            static::query()->insertOrIgnore(['site_id' => $siteId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The site's row, created when missing and locked: call inside a transaction. */
    public static function lockFor(string $siteId): self
    {
        $row = static::query()->whereKey($siteId)->lockForUpdate()->first();
        if ($row !== null) {
            return $row;
        }
        static::query()->insertOrIgnore(['site_id' => $siteId, 'created_at' => now(), 'updated_at' => now()]);

        return static::query()->whereKey($siteId)->lockForUpdate()->firstOrFail();
    }

    public function isBlocked(): bool
    {
        return $this->publish_blocked_at !== null;
    }
}
