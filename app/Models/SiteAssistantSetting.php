<?php

namespace App\Models;

use App\Services\SiteAssistant\Worker\AssistantLedger;
use App\Services\SiteAssistant\Worker\AssistantModels;
use Illuminate\Database\Eloquent\Model;

/**
 * "Stop on all sites" and the worker settings of the site assistant (docs/modules/site-assistant.md). One row.
 *
 * @property bool $stopped
 * @property bool $worker_enabled
 * @property string|null $model
 * @property float $monthly_cap_usd
 * @property float $site_cap_usd
 * @property float $request_cap_usd
 */
class SiteAssistantSetting extends Model
{
    /** The owner's hard limit per month for all sites together. No setting goes above it. */
    public const MAX_MONTHLY_CAP_USD = 50;

    public const DEFAULT_SITE_CAP_USD = 5;

    public const DEFAULT_REQUEST_CAP_USD = 1;

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['id', 'stopped', 'worker_enabled', 'model', 'monthly_cap_usd', 'site_cap_usd', 'request_cap_usd'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'stopped' => false,
        'worker_enabled' => false,
        'monthly_cap_usd' => self::MAX_MONTHLY_CAP_USD,
        'site_cap_usd' => self::DEFAULT_SITE_CAP_USD,
        'request_cap_usd' => self::DEFAULT_REQUEST_CAP_USD,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['stopped' => 'boolean', 'worker_enabled' => 'boolean', 'monthly_cap_usd' => 'float', 'site_cap_usd' => 'float', 'request_cap_usd' => 'float'];
    }

    /** Read from the database every time: a long-running worker must see a change at once. */
    public static function current(): self
    {
        return static::query()->find(1) ?? new self(['id' => 1]);
    }

    /** Read from the database every time: a long-running worker must see the stop at once. */
    public static function stopped(): bool
    {
        return static::query()->whereKey(1)->where('stopped', true)->exists();
    }

    public static function put(bool $stopped): void
    {
        static::query()->updateOrCreate(['id' => 1], ['stopped' => $stopped]);
    }

    public function modelId(): string
    {
        return $this->model ?? AssistantModels::DEFAULT;
    }

    /** The lowest limit that lets a request begin with this model, in whole cents. */
    public static function minCapUsd(string $model): float
    {
        return ceil(AssistantLedger::firstMicros($model) / 10_000) / 100;
    }

    /** Whatever the row says, never above the owner's limit. */
    public function monthlyCapMicros(): int
    {
        return min(self::MAX_MONTHLY_CAP_USD * 1_000_000, self::micros($this->monthly_cap_usd));
    }

    public function siteCapMicros(): int
    {
        return min($this->monthlyCapMicros(), self::micros($this->site_cap_usd));
    }

    public function requestCapMicros(): int
    {
        return min($this->siteCapMicros(), self::micros($this->request_cap_usd));
    }

    private static function micros(mixed $usd): int
    {
        return max(0, (int) round((float) $usd * 1_000_000));
    }
}
