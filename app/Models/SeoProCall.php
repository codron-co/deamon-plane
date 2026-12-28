<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One measurement of a site: credits, cost and, for a day, the answer. Written by SeoProLedger only. */
class SeoProCall extends Model
{
    public const RESERVED = 'reserved';

    /** Waits in the provider's queue under `task_id`, normally until `running_until`; no PHP process is held. */
    public const QUEUED = 'queued';

    public const SETTLED = 'settled';

    public const RELEASED = 'released';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'cost_micros' => 'integer',
            'answer' => 'array',
            'running_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
