<?php

namespace App\Services\Themes;

/**
 * The CMS answered 409 `theme_sync_locked`: another theme sync or cleanup holds
 * the site's lock. Nothing changed on the site and the installation row keeps its
 * state; a queued job releases itself and asks again, a panel/MCP call shows the
 * message so the operator retries later.
 */
class ThemeSyncLockedException extends ThemeRolloutException
{
    public function __construct(
        string $message,
        public readonly string $operation,
    ) {
        parent::__construct($message);
    }
}
