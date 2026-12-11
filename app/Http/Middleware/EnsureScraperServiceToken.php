<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * deamon-scraper worker → Plane ledger API: `Authorization: Bearer <SCRAPER_SERVICE_TOKEN>`,
 * compared in constant time. No token configured = the API does not exist (404).
 */
class EnsureScraperServiceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('scraper.service_token');
        if (trim($token) === '') {
            return response()->json(['error' => 'not_found'], 404);
        }

        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals($token, $given)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        return $next($request);
    }
}
