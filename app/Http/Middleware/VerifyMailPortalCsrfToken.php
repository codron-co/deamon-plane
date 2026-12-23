<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\TokenMismatchException;

/**
 * CSRF check of the customer host. The token is in the page, so no XSRF-TOKEN cookie is set. A form
 * left open longer than the session is shown again instead of an error page.
 */
class VerifyMailPortalCsrfToken extends ValidateCsrfToken
{
    protected $addHttpCookie = false;

    public function handle($request, Closure $next)
    {
        try {
            return parent::handle($request, $next);
        } catch (TokenMismatchException) {
            if ($request->is('api/*', 'favoriler') || $request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => 'page_expired', 'message' => 'Sayfa uzun süre açık kaldı. Sayfayı yenileyip yeniden deneyin.'], 419);
            }

            return redirect($request->is('cikis') ? '/giris' : '/'.ltrim($request->path(), '/'))
                ->with('mail_portal_error', 'Sayfa uzun süre açık kaldı. Yeniden deneyin.');
        }
    }
}
