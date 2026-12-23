<?php

namespace App\Http\Middleware;

use App\Http\Controllers\MailPortal\AuthController;
use App\Models\MailManager;
use App\Models\MailManagerAccess;
use App\Services\MailCustomers\MailActor;
use App\Services\MailCustomers\MailManagers;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed-in people of the customer host. The customer comes from the session and is checked against
 * the access rows on every request; nothing the browser sends names it. When the person, the access
 * or the customer is gone, or the password changed since sign-in, the session ends.
 *
 * Sets `mailSite` (what the shared mail controllers read), `mailAccess` and MailActor. With the
 * parameter `person` only the person is needed (the page where a customer is picked).
 *
 * AuthenticatesRequests puts it before the per-customer throttle.
 */
final class ResolveMailCustomer implements AuthenticatesRequests
{
    public function __construct(private readonly MailManagers $managers) {}

    public function handle(Request $request, Closure $next, string $need = 'customer'): Response
    {
        $manager = Auth::guard('mail')->user();
        if (! $manager instanceof MailManager) {
            return $this->signedOut($request);
        }

        $usable = $this->managers->usable($manager);
        $stamp = $request->session()->get(AuthController::SESSION_STAMP);
        if (! is_string($stamp) || ! hash_equals($manager->sessionStamp(), $stamp) || $usable->isEmpty()) {
            return $this->end($request);
        }

        $request->attributes->set('mailAccesses', $usable);
        if ($need === 'person') {
            return $next($request);
        }

        $siteId = $request->session()->get(AuthController::SESSION_SITE);
        if ($siteId === null && $usable->count() > 1) {
            return $this->wantsJson($request)
                ? $this->json('choose_customer', 'Önce bir müşteri seçin.', 409)
                : redirect('/musteri');
        }

        $access = $siteId === null ? $usable->first() : $usable->firstWhere('site_id', $siteId);
        if (! $access instanceof MailManagerAccess) {
            return $this->end($request);
        }
        $request->session()->put(AuthController::SESSION_SITE, (string) $access->site_id);

        $request->attributes->set('mailSite', $access->site);
        $request->attributes->set('mailAccess', $access);
        $request->attributes->set(MailActor::ATTRIBUTE, MailActor::manager($manager));

        return $next($request);
    }

    private function end(Request $request): Response
    {
        AuthController::signOut($request);

        return $this->signedOut($request);
    }

    private function signedOut(Request $request): Response
    {
        return $this->wantsJson($request)
            ? $this->json('signed_out', 'Oturumunuz kapandı. Devam etmek için yeniden giriş yapın.', 401)
            : redirect('/giris');
    }

    private function wantsJson(Request $request): bool
    {
        return $request->is('api/*', 'favoriler') || $request->expectsJson();
    }

    private function json(string $error, string $message, int $status): Response
    {
        return response()->json(['ok' => false, 'error' => $error, 'message' => $message], $status);
    }
}
