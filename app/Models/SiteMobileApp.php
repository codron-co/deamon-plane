<?php

namespace App\Models;

use App\Services\SiteApps\SiteAppConfigurer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The mobile app of a site. This record alone decides which app a site may send notifications
 * to; the CMS gets a read-only copy of the identity (docs/modules/push-gateway.md).
 */
class SiteMobileApp extends Model
{
    use HasUlids;

    public const TABS = ['shop', 'favorites', 'counter', 'cart', 'info', 'account'];

    /** @var list<string> */
    protected $fillable = [
        'site_id', 'ios_bundle_id', 'apple_team_id', 'android_package', 'android_sha256', 'supported_tabs', 'push_enabled',
        'apns_production_credential_id', 'apns_sandbox_credential_id', 'fcm_credential_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'android_sha256' => 'array',
            'supported_tabs' => 'array',
            'push_enabled' => 'boolean',
            'configured_at' => 'datetime',
            'configure_failed_at' => 'datetime',
        ];
    }

    public static function forSite(Site $site): self
    {
        return static::query()->where('site_id', $site->id)->first() ?? new self(['site_id' => $site->id, 'push_enabled' => false]);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /** @return BelongsTo<PushCredential, $this> */
    public function apnsProduction(): BelongsTo
    {
        return $this->belongsTo(PushCredential::class, 'apns_production_credential_id');
    }

    /** @return BelongsTo<PushCredential, $this> */
    public function apnsSandbox(): BelongsTo
    {
        return $this->belongsTo(PushCredential::class, 'apns_sandbox_credential_id');
    }

    /** @return BelongsTo<PushCredential, $this> */
    public function fcm(): BelongsTo
    {
        return $this->belongsTo(PushCredential::class, 'fcm_credential_id');
    }

    /** App id on a platform (iOS bundle, Android package). */
    public function appId(string $platform): ?string
    {
        return ($platform === 'ios' ? $this->ios_bundle_id : $this->android_package) ?: null;
    }

    public function credential(string $platform, string $environment): ?PushCredential
    {
        return match (true) {
            $platform === 'android' => $this->fcm,
            $environment === 'sandbox' => $this->apnsSandbox,
            default => $this->apnsProduction,
        };
    }

    /** never | ok | pending | failed */
    public function pushState(): string
    {
        return match (true) {
            ! $this->exists => 'never',
            $this->configure_error !== null => 'failed',
            $this->configured_hash === SiteAppConfigurer::hash($this) => 'ok',
            default => 'pending',
        };
    }

    /**
     * For audit rows, the API and MCP: facts and key labels, never a key.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'ios_bundle_id' => $this->ios_bundle_id,
            'apple_team_id' => $this->apple_team_id,
            'android_package' => $this->android_package,
            'android_sha256' => $this->android_sha256 ?? [],
            'supported_tabs' => $this->supported_tabs ?? [],
            'push_enabled' => (bool) $this->push_enabled,
            'apns_production_key' => $this->apnsProduction?->summary(),
            'apns_sandbox_key' => $this->apnsSandbox?->summary(),
            'fcm_key' => $this->fcm?->summary(),
        ];
    }
}
