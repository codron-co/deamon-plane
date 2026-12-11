<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Add-on credits (5.000 for 90 days by default, or a manual grant). Used after the
 * monthly buckets, soonest-expiring first; leftovers expire, they never roll over.
 *
 * @property string $id
 * @property int $credits_total
 * @property int $credits_left
 * @property Carbon $expires_at
 */
class ScraperCreditPack extends Model
{
    use HasUlids;

    public const SOURCE_PURCHASE = 'purchase';

    public const SOURCE_GRANT = 'grant';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scraper_wallet_id',
        'source',
        'credits_total',
        'credits_left',
        'expires_at',
        'granted_by',
        'reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credits_total' => 'integer',
            'credits_left' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ScraperWallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(ScraperWallet::class, 'scraper_wallet_id');
    }
}
