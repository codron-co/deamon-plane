<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Credits held for one worker run. reserved → settled | released | expired;
 * expired → late_settled when the worker settles after the stale sweep refunded it.
 * `allocation` records which buckets paid, so settle / release refund exactly them.
 *
 * @property string $id
 * @property string $scraper_wallet_id
 * @property string $run_ref
 * @property int $credits
 * @property int $places
 * @property array{free_credits?: int, free_places?: int, package?: int, packs?: list<array{id: string, credits: int}>} $allocation
 * @property Carbon|null $period_start
 * @property Carbon|null $free_period_start
 * @property string $status
 * @property int|null $refunded
 * @property int|null $used_credits
 * @property int|null $used_places
 * @property int|null $shortfall
 */
class ScraperReservation extends Model
{
    use HasUlids;

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_RELEASED = 'released';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_LATE_SETTLED = 'late_settled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scraper_wallet_id',
        'run_ref',
        'credits',
        'places',
        'allocation',
        'period_start',
        'free_period_start',
        'status',
        'used_credits',
        'used_places',
        'refunded',
        'shortfall',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'places' => 'integer',
            'allocation' => 'array',
            'period_start' => 'datetime',
            'free_period_start' => 'datetime',
            'used_credits' => 'integer',
            'used_places' => 'integer',
            'refunded' => 'integer',
            'shortfall' => 'integer',
            'closed_at' => 'datetime',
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
