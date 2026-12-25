<?php

namespace App\Models;

use App\Services\Cloudflare\CloudflareHostname;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Self-service sites (docs/modules/site-orders.md). One row; everything is off until a
 * Super Admin turns it on. The webhook secret is encrypted and never shown again.
 *
 * @property bool $enabled
 * @property string|null $webhook_secret
 * @property string $base_domain
 * @property string|null $starter_theme_id
 * @property list<string>|null $theme_ids
 * @property list<string>|null $package_ids
 * @property int $vat_rate
 * @property string|null $support_email
 * @property string|null $account_url
 * @property int|null $cloudflare_setting_id
 */
class SiteOrderSetting extends Model
{
    public const SECRET_MIN = 32;

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = [
        'id', 'enabled', 'webhook_secret', 'base_domain', 'starter_theme_id', 'theme_ids', 'package_ids',
        'vat_rate', 'support_email', 'account_url', 'cloudflare_setting_id',
    ];

    /** @var list<string> */
    protected $hidden = ['webhook_secret'];

    /** @var array<string, mixed> */
    protected $attributes = ['enabled' => false, 'base_domain' => 'sitehemen.com', 'vat_rate' => 20];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'webhook_secret' => 'encrypted',
            'theme_ids' => 'array',
            'package_ids' => 'array',
            'vat_rate' => 'integer',
            'cloudflare_setting_id' => 'integer',
        ];
    }

    public static function current(): self
    {
        return static::query()->find(1) ?? new self(['id' => 1]);
    }

    /** The one switch: off = no order is recorded, nothing is built, stopped or mailed. */
    public static function isOn(): bool
    {
        return static::current()->enabled;
    }

    public function hasSecret(): bool
    {
        return strlen((string) $this->webhook_secret) >= self::SECRET_MIN;
    }

    public function domain(): string
    {
        return CloudflareHostname::host((string) $this->base_domain);
    }

    /**
     * Only what is ticked here is sold. A package marked internal may be ticked too: internal keeps it off the
     * package screens of the sites, and these packages are offered in the shop alone.
     */
    public function sells(SitePackage $package): bool
    {
        return $package->is_active && in_array((string) $package->id, $this->package_ids ?? [], true);
    }

    /** @return Collection<int, SitePackage> */
    public function packages(): Collection
    {
        return SitePackage::query()->whereIn('id', $this->package_ids ?? [])->orderBy('sort')->orderBy('name')->get()
            ->filter(fn (SitePackage $package): bool => $this->sells($package))->values();
    }

    /** @return array<string, mixed> */
    public function auditSnapshot(): array
    {
        return [
            'enabled' => $this->enabled,
            'has_secret' => $this->hasSecret(),
            'base_domain' => $this->base_domain,
            'starter_theme_id' => $this->starter_theme_id,
            'theme_ids' => $this->theme_ids ?? [],
            'package_ids' => $this->package_ids ?? [],
            'vat_rate' => $this->vat_rate,
            'support_email' => $this->support_email,
            'account_url' => $this->account_url,
            'cloudflare_setting_id' => $this->cloudflare_setting_id,
        ];
    }
}
