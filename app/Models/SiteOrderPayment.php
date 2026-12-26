<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One payment of an order and the period it bought. Append-only.
 *
 * @property string $payment_no
 * @property string $kind
 * @property string $source
 * @property string $period
 * @property string|null $total
 * @property string $currency
 * @property Carbon $period_start
 * @property Carbon $period_end
 */
class SiteOrderPayment extends Model
{
    use HasUlids;

    public const KIND_NEW = 'new';

    public const KIND_RENEWAL = 'renewal';

    /** @var list<string> */
    protected $fillable = [
        'site_order_id', 'payment_no', 'kind', 'source', 'period', 'total', 'currency', 'period_start', 'period_end', 'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['total' => 'decimal:2', 'period_start' => 'datetime', 'period_end' => 'datetime'];
    }

    /** @return BelongsTo<SiteOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SiteOrder::class, 'site_order_id');
    }
}
