<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * What a customer site asked for: a package, add-ons, or both. It never changes the
 * package by itself; a Super Admin applies it (SiteAgreementManager::applyRequest).
 * Names, quantities and prices are a snapshot, so the row stays readable after the
 * catalog changed. `addons[].quantity` is how many the site wants on top of what it has.
 *
 * @property string $id
 * @property string $reference
 * @property string $site_id
 * @property string|null $open_site_id
 * @property string $status
 * @property string $period
 * @property string|null $site_package_id
 * @property string|null $package_slug
 * @property string|null $package_name
 * @property string|null $package_price
 * @property list<array{id: string, slug: string, name: string, quantity: int, unit_price: string|null, currency?: string, setup?: array{price: string, from: bool}|null}> $addons
 * @property string|null $total
 * @property string $currency
 * @property string|null $note
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $receipt_name
 * @property string|null $receipt_mime
 * @property int|null $receipt_size
 * @property string|null $receipt_sha256
 * @property Carbon|null $receipt_at
 * @property string|null $decision_note
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Site|null $site
 * @property-read SitePackage|null $package
 * @property-read User|null $decider
 */
class SitePackageRequest extends Model
{
    use HasUlids;

    public const STATUS_OPEN = 'open';

    public const STATUS_RECEIPT_SENT = 'receipt_sent';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELLED = 'cancelled';

    /** Still waiting for the owner. */
    public const WAITING = [self::STATUS_OPEN, self::STATUS_RECEIPT_SENT];

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_RECEIPT_SENT, self::STATUS_APPROVED, self::STATUS_DECLINED, self::STATUS_CANCELLED];

    /** No 0/O and 1/I: the customer types it into a bank transfer. */
    private const REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Written by SitePackageRequests and SiteAgreementManager only.
     *
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'package_price' => 'decimal:2',
            'addons' => 'array',
            'total' => 'decimal:2',
            'receipt_size' => 'integer',
            'receipt_at' => 'datetime',
            'decided_at' => 'datetime',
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
     * @return BelongsTo<SitePackage, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(SitePackage::class, 'site_package_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The file itself; its name, type and size are on this row.
     *
     * @return HasOne<SitePackageRequestReceipt, $this>
     */
    public function receipt(): HasOne
    {
        return $this->hasOne(SitePackageRequestReceipt::class);
    }

    public function isWaiting(): bool
    {
        return in_array($this->status, self::WAITING, true);
    }

    public function hasReceipt(): bool
    {
        return $this->receipt_sha256 !== null;
    }

    /** A receipt arrived, but its file was deleted at the end of its retention. */
    public function receiptExpired(): bool
    {
        return $this->hasReceipt() && ! $this->receipt()->exists();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereIn('status', self::WAITING);
    }

    public static function waitingCount(): int
    {
        return self::query()->waiting()->count();
    }

    public static function newReference(): string
    {
        do {
            $reference = 'PK-';
            for ($i = 0; $i < 6; $i++) {
                $reference .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
        } while (self::query()->where('reference', $reference)->exists());

        return $reference;
    }
}
