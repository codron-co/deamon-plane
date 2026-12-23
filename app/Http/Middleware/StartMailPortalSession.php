<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer host's session: same store as the staff panel, but its own cookie, which belongs to
 * this host only whatever SESSION_DOMAIN says. A cookie is encrypted under its name, so the value
 * of a staff cookie does not open a session here, nor the other way round.
 */
final class StartMailPortalSession extends StartSession
{
    private const COOKIE = 'mail-portal';

    public function handle($request, Closure $next)
    {
        $store = $this->manager->driver();
        $name = $store->getName();
        $store->setName(self::cookieName($request));

        try {
            return parent::handle($request, $next);
        } finally {
            $store->setName($name);
        }
    }

    /**
     * `__Host-`: browsers accept it only with Secure, path / and no Domain.
     */
    public static function cookieName(Request $request): string
    {
        return ($request->isSecure() ? '__Host-' : '').self::COOKIE;
    }

    protected function addCookieToResponse(Response $response, Session $session)
    {
        $response->headers->setCookie(new Cookie(
            $session->getName(),
            $session->getId(),
            $this->getCookieExpirationDate(),
            '/',
            null,
            str_starts_with($session->getName(), '__Host-'),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }
}
