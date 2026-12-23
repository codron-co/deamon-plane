<?php

namespace App\Services\MailCustomers;

use Illuminate\Http\Request;

/**
 * The customer host (`ops.mail_portal.host`, posta.codron.co): its name and its links.
 */
final class MailPortal
{
    public static function host(): string
    {
        return strtolower(trim((string) config('ops.mail_portal.host')));
    }

    public static function isHost(Request $request): bool
    {
        return self::host() !== '' && strtolower(rtrim($request->getHost(), '.')) === self::host();
    }

    /**
     * The visitor for a rate limit: an IPv4 address, or the /64 of an IPv6 one, which a single
     * connection has all addresses of.
     */
    public static function network(Request $request): string
    {
        $packed = inet_pton((string) $request->ip());
        if ($packed === false) {
            return 'unknown';
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return strlen($packed) === 4 ? (string) inet_ntop($packed) : inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * Always https on the customer host, whoever asks (a CMS call, the staff panel, a queue worker).
     */
    public static function url(string $path = ''): string
    {
        return 'https://'.self::host().'/'.ltrim($path, '/');
    }
}
