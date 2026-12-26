<?php

namespace App\Models;

use App\Models\Scopes\CmsSitesScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of the assistant worker: model, tokens, money, time, outcome. Written by AssistantLedger only.
 * No text of the customer, the site or the model is kept.
 */
class SiteAssistantRun extends Model
{
    use HasUlids;
    use MassPrunable;

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FROM_QUEUE = 'queue';

    public const FROM_MEASURE = 'measure';

    /** Outcomes. */
    public const SUBMITTED = 'submitted';

    public const ASKED = 'asked';

    public const HANDED_OVER = 'handed_over';

    /** Unfinished; another run may take the request. */
    public const GAVE_BACK = 'gave_back';

    /** The request was no longer the worker's. */
    public const LOST = 'lost';

    /** The process ended without a word. */
    public const DIED = 'died';

    public const KEEP_MONTHS = 13;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sample' => 'integer',
            'model_calls' => 'integer', 'tool_calls' => 'integer',
            'input_tokens' => 'integer', 'cache_write_tokens' => 'integer', 'cache_read_tokens' => 'integer', 'output_tokens' => 'integer',
            'cost_micros' => 'integer', 'reserved_micros' => 'integer',
            'running_until' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScope(CmsSitesScope::class)->withTrashed();
    }

    /** Booked so far: what is known plus what a call without an answer may have cost. */
    public function bookedMicros(): int
    {
        return $this->cost_micros + $this->reserved_micros;
    }

    public function seconds(): ?int
    {
        return $this->started_at === null || $this->finished_at === null ? null : (int) $this->started_at->diffInSeconds($this->finished_at);
    }

    /** What the list shows: a run whose time is long over has died, also before the ledger notes it. */
    public function outcome(): string
    {
        return $this->state === self::RUNNING
            ? ($this->running_until?->isFuture() ? self::RUNNING : self::DIED)
            : (string) $this->result;
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('started_at', '<', now()->subMonths(self::KEEP_MONTHS));
    }
}
