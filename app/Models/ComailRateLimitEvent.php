<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One send refused by the hourly limit of a mail domain. Holds the domain and
 * the time only: no sender address, recipient, subject or content.
 */
class ComailRateLimitEvent extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    public const UPDATED_AT = null;

    protected $fillable = [
        'domain',
        'fingerprint',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('occurred_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
