<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only credit movement. `credits` / `places` are signed against the balance.
 *
 * @property int $id
 * @property string $type
 * @property int $credits
 * @property int $places
 * @property string|null $run_ref
 * @property string|null $reservation_id
 * @property array<string, mixed>|null $meta
 * @property string $actor
 * @property Carbon|null $created_at
 */
class ScraperLedgerEntry extends Model
{
    public const TYPES = ['grant', 'reserve', 'settle', 'release', 'purchase', 'expire', 'adjust'];

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scraper_wallet_id',
        'type',
        'credits',
        'places',
        'run_ref',
        'reservation_id',
        'meta',
        'actor',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'places' => 'integer',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ScraperLedgerEntry $entry): void {
            $entry->created_at ??= now();
        });
    }

    /**
     * @return BelongsTo<ScraperWallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(ScraperWallet::class, 'scraper_wallet_id');
    }
}
