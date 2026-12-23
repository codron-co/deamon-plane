<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every answer of the customer host: own files only, no inline script, never framed, cached or
 * indexed, and no address (it may hold a token) handed to another site.
 */
final class MailPortalHeaders
{
    private const CSP = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
        ."connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        // Routed here by a forged X-Forwarded-Host on another host.
        abort_unless($request->attributes->has(RestrictMailPortalHost::ATTRIBUTE), 404);

        app()->setLocale('tr');

        return self::apply($next($request));
    }

    public static function apply(Response $response): Response
    {
        $response->headers->add([
            'Content-Security-Policy' => self::CSP,
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);

        return $response;
    }
}
