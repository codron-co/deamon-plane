<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** How many notifications a site sent on a day, by outcome and reason. */
class PushDailyCount extends Model
{
    use MassPrunable;

    public const RETENTION_DAYS = 90;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['total' => 'integer'];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('day', '<', now()->subDays(self::RETENTION_DAYS)->toDateString());
    }

    /**
     * @param  array<string, array{status: string, reason: string, total: int}>  $groups
     */
    public static function add(string $siteId, string $platform, array $groups): void
    {
        foreach ($groups as $group) {
            $key = [
                'site_id' => $siteId,
                'day' => now()->toDateString(),
                'platform' => $platform,
                'status' => $group['status'],
                'reason' => $group['reason'],
            ];
            static::query()->insertOrIgnore($key + ['total' => 0]);
            static::query()->where($key)->increment('total', $group['total']);
        }
    }

    /**
     * Totals of the last days: by status, and the reasons of what was not sent.
     *
     * @return array{statuses: array<string, int>, reasons: list<array{platform: string, status: string, reason: string, total: int}>}
     */
    public static function summary(?string $siteId = null, int $days = 7): array
    {
        $rows = static::query()
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId))
            ->where('day', '>', now()->subDays($days)->toDateString())
            ->selectRaw('platform, status, reason, sum(total) as total')
            ->groupBy('platform', 'status', 'reason')
            ->orderByDesc('total')
            ->get();

        return [
            'statuses' => $rows->groupBy('status')->map(fn ($group): int => (int) $group->sum('total'))->all(),
            'reasons' => $rows->where('status', '!=', 'sent')->take(10)->map(fn (self $row): array => [
                'platform' => (string) $row->platform,
                'status' => (string) $row->status,
                'reason' => (string) $row->reason,
                'total' => $row->total,
            ])->values()->all(),
        ];
    }
}
