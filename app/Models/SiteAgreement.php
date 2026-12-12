<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What one site bought: package, add-ons, period, special price and discount.
 * `ends_at` is information only; nothing switches off by itself.
 *
 * `revision` grows with every change the CMS has to hear about and never goes
 * back, so a removed agreement keeps its row with `site_package_id` null.
 *
 * @property string $id
 * @property string $site_id
 * @property string|null $site_package_id
 * @property string $mode
 * @property string $period
 * @property string|null $package_price
 * @property string $discount_type
 * @property string|null $discount_value
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $note
 * @property int $revision
 * @property int|null $pushed_revision
 * @property Carbon|null $pushed_at
 * @property string|null $pushed_connection
 * @property Carbon|null $push_failed_at
 * @property string|null $push_error
 */
class SiteAgreement extends Model
{
    use HasUlids;

    public const MODE_OBSERVE = 'observe';

    public const MODE_ENFORCE = 'enforce';

    public const MODES = [self::MODE_OBSERVE, self::MODE_ENFORCE];

    public const PERIOD_MONTHLY = 'monthly';

    public const PERIOD_YEARLY = 'yearly';

    public const PERIODS = [self::PERIOD_MONTHLY, self::PERIOD_YEARLY];

    public const DISCOUNT_NONE = 'none';

    public const DISCOUNT_PERCENT = 'percent';

    public const DISCOUNT_FIXED = 'fixed';

    public const DISCOUNTS = [self::DISCOUNT_NONE, self::DISCOUNT_PERCENT, self::DISCOUNT_FIXED];

    public const PUSH_IN_SYNC = 'in_sync';

    public const PUSH_PENDING = 'pending';

    public const PUSH_FAILED = 'failed';

    /** The CMS is older than the entitlement endpoint. */
    public const PUSH_UNSUPPORTED = 'unsupported';

    /**
     * Special prices the last SiteAgreementManager::save() put back to the list price
     * because the package or the period changed. Not stored on the row.
     *
     * @var list<array{field: string, addon?: string, value: string}>
     */
    public array $resetPrices = [];

    /**
     * `revision` and the push columns are written by SiteAgreementManager and
     * SiteEntitlementsAgent only.
     *
     * @var list<string>
     */
    protected $fillable = [
        'site_id', 'site_package_id', 'mode', 'period', 'package_price', 'discount_type', 'discount_value',
        'starts_at', 'ends_at', 'note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'package_price' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'starts_at' => 'date',
            'ends_at' => 'date',
            'revision' => 'integer',
            'pushed_revision' => 'integer',
            'pushed_at' => 'datetime',
            'push_failed_at' => 'datetime',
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
     * @return BelongsTo<SitePackage, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SitePackage::class, 'site_package_id');
    }

    /**
     * @return HasMany<SiteAgreementAddon, $this>
     */
    public function addons(): HasMany
    {
        return $this->hasMany(SiteAgreementAddon::class);
    }

    /** False once the agreement was removed (the row only keeps the revision). */
    public function isAssigned(): bool
    {
        return $this->site_package_id !== null;
    }

    public function isEnforced(): bool
    {
        return $this->isAssigned() && $this->mode === self::MODE_ENFORCE;
    }

    public function pushState(): string
    {
        if ($this->push_error === 'unsupported') {
            return self::PUSH_UNSUPPORTED;
        }

        if ($this->push_error !== null) {
            return self::PUSH_FAILED;
        }

        return $this->pushed_revision !== null && $this->pushed_revision >= $this->revision
            ? self::PUSH_IN_SYNC
            : self::PUSH_PENDING;
    }
}
