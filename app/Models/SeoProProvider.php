<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Account of one measurement provider. The credentials stay in Plane, encrypted; no site, screen,
 * audit row or log ever gets them (docs/modules/seo-pro.md).
 */
class SeoProProvider extends Model
{
    public const DATAFORSEO = 'dataforseo';

    public const PAGESPEED = 'pagespeed';

    /** Answer engines, in the order the sites see them. */
    public const ENGINES = ['openai', 'gemini', 'anthropic', 'perplexity'];

    public const SLUGS = [self::DATAFORSEO, ...self::ENGINES, self::PAGESPEED];

    protected $primaryKey = 'slug';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['slug', 'enabled', 'login', 'secret', 'model'];

    /** @var list<string> */
    protected $hidden = ['login', 'secret'];

    /** @var array<string, mixed> */
    protected $attributes = ['enabled' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'login' => 'encrypted',
            'secret' => 'encrypted',
            'checked_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }

    public static function named(string $slug): self
    {
        return static::query()->find($slug) ?? self::blank($slug);
    }

    /** @return Collection<string, self> all providers, stored or not */
    public static function everyone(): Collection
    {
        $stored = static::query()->get()->keyBy('slug');

        return collect(self::SLUGS)->mapWithKeys(static fn (string $slug): array => [$slug => $stored->get($slug) ?? self::blank($slug)]);
    }

    /** Gemini starts switched off: Google's terms need the owner's decision first. */
    private static function blank(string $slug): self
    {
        return new self(['slug' => $slug, 'enabled' => $slug !== 'gemini']);
    }

    public function isEngine(): bool
    {
        return in_array($this->slug, self::ENGINES, true);
    }

    /** Google charges nothing for PageSpeed Insights; everything else costs money. */
    public function isPaid(): bool
    {
        return $this->slug !== self::PAGESPEED;
    }

    public function hasSecret(): bool
    {
        return filled($this->attributes['secret'] ?? null)
            && ($this->slug !== self::DATAFORSEO || filled($this->attributes['login'] ?? null));
    }

    public function isReady(): bool
    {
        return $this->enabled && $this->hasSecret();
    }

    /** DataForSEO said so within the last hour: the sites see it as not open yet. After that it is asked again. */
    public function isOutOfMoney(): bool
    {
        return $this->slug === self::DATAFORSEO && $this->last_error === 'no_balance' && $this->last_error_at?->gt(now()->subHour()) === true;
    }

    public function modelName(): string
    {
        return (string) ($this->model ?: config('seo_pro.engines.'.$this->slug.'.model'));
    }

    /** missing | off | broken | ready */
    public function state(): string
    {
        return match (true) {
            ! $this->hasSecret() => 'missing',
            ! $this->enabled => 'off',
            $this->last_error !== null => 'broken',
            default => 'ready',
        };
    }

    public function recordError(string $code): void
    {
        $this->forceFill(['last_error' => mb_substr($code, 0, 64), 'last_error_at' => now()])->save();
    }

    public function recordSuccess(): void
    {
        if ($this->last_error !== null) {
            $this->forceFill(['last_error' => null, 'last_error_at' => null])->save();
        }
    }

    /**
     * For audit rows: facts, never a credential.
     *
     * @return array{provider: string, enabled: bool, has_secret: bool, model: string|null}
     */
    public function auditSnapshot(): array
    {
        return [
            'provider' => $this->slug,
            'enabled' => $this->enabled,
            'has_secret' => $this->hasSecret(),
            'model' => $this->isEngine() ? $this->modelName() : null,
        ];
    }
}
