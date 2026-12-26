<?php

namespace App\Services\SiteAssistant\Worker;

use App\Models\Site;
use Illuminate\Support\Facades\Cache;

/**
 * A short rest after an error that the next run would meet as well: every run uses up one of the request's
 * three tries on the site. For all sites (the model service) or for one: its tools do not answer, what waits
 * there has used up its limit, or it is being measured. A site that does not answer the signed calls is left out
 * by AssistantQueue already.
 */
final class AssistantPause
{
    public const PASSING_SECONDS = 600;

    public const ACCOUNT_SECONDS = 3600;

    private const REFUSED_SECONDS = 7 * 86400;

    private const KEY = 'site-assistant:pause';

    public static function all(string $reason, int $seconds): void
    {
        Cache::put(self::KEY, $reason, $seconds);
    }

    /** Why nothing is started right now. */
    public static function reason(): ?string
    {
        $reason = Cache::get(self::KEY);

        return is_string($reason) ? $reason : null;
    }

    public static function lift(): void
    {
        Cache::forget(self::KEY);
        self::accepted();
    }

    /** Notes a request the model service did not accept. True: another one was refused before it, with none accepted in between. */
    public static function refused(string $request): bool
    {
        $refused = Cache::get(self::KEY.':refused');
        $refused = array_values(array_unique([...(is_array($refused) ? $refused : []), $request]));
        Cache::put(self::KEY.':refused', array_slice($refused, -2), self::REFUSED_SECONDS);

        return count($refused) > 1;
    }

    public static function accepted(): void
    {
        Cache::forget(self::KEY.':refused');
    }

    public static function site(Site $site, int $seconds = self::PASSING_SECONDS): void
    {
        Cache::put(self::KEY.':'.$site->id, true, $seconds);
    }

    public static function holds(Site $site): bool
    {
        return Cache::has(self::KEY.':'.$site->id);
    }

    public static function liftSite(Site $site): void
    {
        Cache::forget(self::KEY.':'.$site->id);
    }
}
