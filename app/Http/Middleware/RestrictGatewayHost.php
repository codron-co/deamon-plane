<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * mcp.codron.co yalnız ChatGPT/Claude eklenti kapısıdır: bu alan adından gelen istekte yalnız
 * /deamon altı ve OAuth/OpenAI keşif dosyaları açıktır. Plane'in staff paneli, staff MCP'si,
 * site ajan uçları ve webhook'lar bu adreste hiç yoktur (404), ters vekil kuralına güvenilmez.
 */
final class RestrictGatewayHost
{
    /** @var list<string> Yalnız kapıya ayrılmış alan adları. */
    public const GATEWAY_ONLY_HOSTS = ['mcp.codron.co'];

    /** @var list<string> Bu alan adlarında açık yol önekleri (baştaki / olmadan). */
    private const ALLOWED_PREFIXES = [
        'deamon/',
        '.well-known/oauth-protected-resource/deamon',
        '.well-known/oauth-authorization-server/deamon',
    ];

    /** @var list<string> Bu alan adlarında açık tam yollar. */
    private const ALLOWED_PATHS = [
        'deamon',
        '.well-known/openai-apps-challenge',
        'up',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // The Host header itself: trusted proxies are static state, so in a long-lived process
        // getHost() may already follow a forged X-Forwarded-Host.
        $direct = $request->duplicate();
        $direct->headers->remove('X-Forwarded-Host');
        if (! in_array(strtolower($direct->getHost()), self::GATEWAY_ONLY_HOSTS, true)) {
            return $next($request);
        }

        $path = ltrim($request->path(), '/');

        if (in_array($path, self::ALLOWED_PATHS, true)) {
            return $next($request);
        }

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $next($request);
            }
        }

        return response('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
