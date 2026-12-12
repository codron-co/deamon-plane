<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A site that took a listing; one row per site and listing.
 *
 * @property string $listing_id
 * @property string $site_id
 * @property int $version
 */
class AutomationMarketInstall extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
