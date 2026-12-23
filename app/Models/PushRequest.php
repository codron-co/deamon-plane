<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One send call of a site, kept for a day so a repeated call gets the same answer. Results are
 * kept by position only: no device token, no text.
 */
class PushRequest extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'device_count' => 'integer',
            'results' => 'array',
            'running_until' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now());
    }
}
