<?php

namespace App\Services\SiteOrders;

use App\Models\CoolifyConnection;
use App\Models\PlatformMailSetting;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Models\Theme;

/** What has to be there before a paying customer can get a site without anybody's help. */
final class SiteOrderReadiness
{
    /** @return array<string, bool> */
    public static function checks(SiteOrderSetting $settings): array
    {
        $packages = $settings->packages();

        return [
            'secret' => $settings->hasSecret(),
            'packages' => $packages->isNotEmpty() && $packages->every(static fn (SitePackage $package): bool => (float) $package->price_monthly > 0 && (float) $package->price_yearly > 0),
            'theme' => filled($settings->starter_theme_id) && Theme::query()->where('theme_id', $settings->starter_theme_id)->exists(),
            'mail' => PlatformMailSetting::current()->isReady(),
            'coolify' => CoolifyConnection::default() instanceof CoolifyConnection,
        ];
    }

    /** @return list<string> */
    public static function missing(SiteOrderSetting $settings): array
    {
        return array_keys(array_filter(self::checks($settings), static fn (bool $ok): bool => ! $ok));
    }
}
