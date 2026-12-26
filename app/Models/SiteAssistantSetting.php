<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "Stop on all sites" of the site assistant (docs/modules/site-assistant.md). One row. */
class SiteAssistantSetting extends Model
{
    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['id', 'stopped'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['stopped' => 'boolean'];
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
}
