<?php

namespace App\Http\Middleware;

use App\Services\MailCustomers\MailPortal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * On the customer host (posta.codron.co) only the routes registered for it (routes/mail-portal.php)
 * and /up exist. The staff panel, its login, MCP, the site API, webhooks and the checkout answer
 * 404 there, also ones added later: a route counts only when it is bound to this host. The other
 * way round, the customer routes are bound to their host, so they are 404 everywhere else.
 */
final class RestrictMailPortalHost
{
    /** Set when the connection itself named this host, before proxy headers are read. */
    public const ATTRIBUTE = 'mailPortalHost';

    public function __construct(private readonly Router $router) {}

    public function handle(Request $request, Closure $next): Response
    {
        // The Host header itself: trusted proxies are static state, so getHost() may already
        // follow a forged X-Forwarded-Host.
        $direct = $request->duplicate();
        $direct->headers->remove('X-Forwarded-Host');
        if (! MailPortal::isHost($direct)) {
            return $next($request);
        }

        $request->attributes->set(self::ATTRIBUTE, true);

        $path = trim($request->path(), '/');
        if ($path === '' && $request->isMethodSafe()) {
            // A path, not a URL: this runs before the proxy's https is known, so a URL would say http.
            return MailPortalHeaders::apply(response('', 302, ['Location' => '/kutular']));
        }

        if ($path === 'up' || $this->isPortalRoute($direct)) {
            return $next($request);
        }

        return MailPortalHeaders::apply(response('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }

    private function isPortalRoute(Request $request): bool
    {
        try {
            return $this->router->getRoutes()->match($request)->getDomain() === MailPortal::host();
        } catch (HttpExceptionInterface) {
            return false;
        }
    }
}
