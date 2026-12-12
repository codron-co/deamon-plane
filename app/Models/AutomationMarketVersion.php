<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * One published version of a market listing, kept as it was sent.
 *
 * @property int $id
 * @property string $listing_id
 * @property int $version
 * @property string $name
 * @property string $summary
 * @property string $description
 * @property string $category
 * @property string $publisher
 * @property string $cms_version
 * @property list<string> $modules
 * @property string $graph
 * @property string $content_hash
 * @property string $graph_hash
 * @property Carbon $created_at
 */
class AutomationMarketVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['modules' => 'array', 'version' => 'integer', 'created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<AutomationMarketListing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(AutomationMarketListing::class, 'listing_id');
    }

    /** As objects, so an empty input goes out as {} again. */
    public function graphObject(): stdClass
    {
        $graph = json_decode($this->graph);

        return $graph instanceof stdClass ? $graph : new stdClass;
    }

    /**
     * @return array<string, mixed>
     */
    public function graphArray(): array
    {
        $graph = json_decode($this->graph, true);

        return is_array($graph) ? $graph : [];
    }
}
