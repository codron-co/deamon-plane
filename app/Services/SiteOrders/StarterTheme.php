<?php

namespace App\Services\SiteOrders;

use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Models\Theme;

/**
 * Which theme an order gets: the one it asked for when the settings allow it and the catalog
 * has it, else the starter theme. `fallback` says why the wish was not followed.
 */
final class StarterTheme
{
    public const NOT_ALLOWED = 'not_allowed';

    public const NOT_IN_CATALOG = 'not_in_catalog';

    private function __construct(public readonly ?Theme $theme, public readonly ?string $fallback) {}

    public static function for(SiteOrder $order, SiteOrderSetting $settings): self
    {
        $starter = (string) $settings->starter_theme_id;
        $wanted = (string) $order->requested_theme;
        $fallback = null;

        if ($wanted !== '') {
            if ($wanted !== $starter && ! in_array($wanted, $settings->theme_ids ?? [], true)) {
                $fallback = self::NOT_ALLOWED;
            } else {
                $theme = self::find($wanted);
                if ($theme instanceof Theme) {
                    return new self($theme, null);
                }
                $fallback = self::NOT_IN_CATALOG;
            }
        }

        return new self($starter === '' ? null : self::find($starter), $fallback);
    }

    private static function find(string $id): ?Theme
    {
        return Theme::query()->where('theme_id', $id)->first();
    }
}
