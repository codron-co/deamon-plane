<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The one switch that stops every push notification. */
class PushGatewaySetting extends Model
{
    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['id', 'paused_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['paused_at' => 'datetime'];
    }

    public static function current(): self
    {
        return static::query()->find(1) ?? new self(['id' => 1]);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }
}
