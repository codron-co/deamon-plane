<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A site's complaint about a market listing.
 *
 * @property int $id
 * @property string $listing_id
 * @property string|null $site_id
 * @property int $version
 * @property string $reason
 * @property string|null $note
 * @property string|null $open_key
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property-read Site|null $site
 * @property-read User|null $closer
 */
class AutomationMarketReport extends Model
{
    public const REASONS = ['harmful', 'broken', 'spam', 'other'];

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'closed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<AutomationMarketListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(AutomationMarketListing::class, 'listing_id');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
