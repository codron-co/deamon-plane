<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One add-on on a site's agreement. `unit_price` null = the add-on's list price.
 *
 * @property string $site_agreement_id
 * @property string $site_addon_id
 * @property int $quantity
 * @property string|null $unit_price
 * @property string|null $setup_price agreed one-time fee, null = list price
 */
class SiteAgreementAddon extends Model
{
    use HasUlids;

    /**
     * @var list<string>
     */
    protected $fillable = ['site_agreement_id', 'site_addon_id', 'quantity', 'unit_price', 'setup_price'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price' => 'decimal:2', 'setup_price' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<SiteAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(SiteAgreement::class, 'site_agreement_id');
    }

    /**
     * @return BelongsTo<SiteAddon, $this>
     */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(SiteAddon::class, 'site_addon_id');
    }
}
