<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Meta app used for Facebook Login (its Facebook app id and secret, not the Instagram ones of
 * InstagramSetting) and the switch that opens the feature to every site.
 */
class InstagramLiveSetting extends Model
{
    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['id', 'app_id', 'app_secret', 'open_to_all'];

    /** @var list<string> */
    protected $hidden = ['app_secret'];

    /** @var array<string, mixed> */
    protected $attributes = ['open_to_all' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['app_secret' => 'encrypted', 'open_to_all' => 'boolean'];
    }

    public static function current(): self
    {
        return static::query()->find(1) ?? new self(['id' => 1]);
    }

    public function hasAppSecret(): bool
    {
        return filled($this->attributes['app_secret'] ?? null);
    }

    public function isReady(): bool
    {
        return filled($this->app_id) && $this->hasAppSecret();
    }
}
