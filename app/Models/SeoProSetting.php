<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Plane-wide limits of the paid SEO measurements (docs/modules/seo-pro.md). One row. */
class SeoProSetting extends Model
{
    public const DEFAULT_CAP_USD = 5;

    public const DEFAULT_SITE_CAP_USD = 1;

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['id', 'daily_cap_usd', 'site_daily_cap_usd', 'usd_try_rate'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['daily_cap_usd' => 'float', 'site_daily_cap_usd' => 'float', 'usd_try_rate' => 'float'];
    }

    public static function current(): self
    {
        return static::query()->find(1) ?? new self(['id' => 1, 'daily_cap_usd' => self::DEFAULT_CAP_USD, 'site_daily_cap_usd' => self::DEFAULT_SITE_CAP_USD]);
    }

    /** With either cap at 0 only the free measurements work. */
    public function spends(): bool
    {
        return $this->siteCapMicros() > 0;
    }

    /** Dollars as kuruş at the rate typed in here; null without one. Plane asks nobody for a rate. */
    public function kurus(int $micros): ?int
    {
        $rate = (float) $this->usd_try_rate;

        return $rate > 0 ? (int) round($micros * $rate / 10_000) : null;
    }

    public function capMicros(): int
    {
        return max(0, (int) round((float) $this->daily_cap_usd * 1_000_000));
    }

    /** Share of one site; never more than there is for all of them. */
    public function siteCapMicros(): int
    {
        return min($this->capMicros(), max(0, (int) round((float) $this->site_daily_cap_usd * 1_000_000)));
    }
}
