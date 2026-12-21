<?php

use App\Http\Controllers\DeamonMcp\AuthorizeController;
use App\Http\Controllers\DeamonMcp\GatewayController;
use App\Http\Controllers\DeamonMcp\LegalController;
use App\Http\Controllers\DeamonMcp\OAuthServerController;
use Illuminate\Support\Facades\Route;

// Deamon MCP gateway (docs/modules/deamon-mcp-gateway.md): no session, cookie or CSRF.
// Public base https://mcp.codron.co/deamon (shared host; other products get other prefixes), so
// everything lives under /deamon except the RFC 8414 / RFC 9728 path-inserted well-known URLs.
// Host-agnostic: also answers on plane.codron.co/deamon. No `web` group: the browser half uses
// its own /deamon-scoped cookie, never Plane's session (AuthorizeController).

$protectedResource = [OAuthServerController::class, 'protectedResource'];
$authorizationServer = [OAuthServerController::class, 'authorizationServer'];
$challenge = [OAuthServerController::class, 'openaiChallenge'];

Route::get('/.well-known/oauth-protected-resource/deamon/mcp', $protectedResource)->name('deamon-mcp.protected-resource');
Route::get('/.well-known/oauth-protected-resource/deamon', $protectedResource)->name('deamon-mcp.protected-resource.base');
Route::get('/.well-known/oauth-authorization-server/deamon', $authorizationServer)->name('deamon-mcp.authorization-server');
// OpenAI domain verification is host-level: whichever app owns the root of the host answers it.
Route::get('/.well-known/openai-apps-challenge', $challenge)->name('deamon-mcp.openai-challenge');

Route::prefix('deamon')->name('deamon-mcp.')->group(function () use ($protectedResource, $authorizationServer, $challenge): void {
    Route::get('/.well-known/oauth-protected-resource', $protectedResource)->name('protected-resource.prefixed');
    Route::get('/.well-known/oauth-protected-resource/mcp', $protectedResource)->name('protected-resource.prefixed.mcp');
    Route::get('/.well-known/oauth-authorization-server', $authorizationServer)->name('authorization-server.prefixed');
    Route::get('/.well-known/openai-apps-challenge', $challenge)->name('openai-challenge.prefixed');

    Route::get('/oauth/authorize', [AuthorizeController::class, 'show'])
        ->middleware('throttle:30,1,deamon-mcp-authorize')
        ->name('authorize');
    Route::post('/oauth/authorize/{authorization}', [AuthorizeController::class, 'submit'])
        ->middleware('throttle:20,1,deamon-mcp-authorize-submit')
        ->name('authorize.submit');
    Route::get('/oauth/site-callback', [AuthorizeController::class, 'siteCallback'])
        ->middleware('throttle:30,1,deamon-mcp-site-callback')
        ->name('site-callback');

    Route::post('/oauth/register', [OAuthServerController::class, 'register'])
        ->middleware('throttle:10,1,deamon-mcp-register')
        ->name('oauth.register');
    Route::post('/oauth/token', [OAuthServerController::class, 'token'])
        ->middleware('throttle:60,1,deamon-mcp-token')
        ->name('oauth.token');
    Route::post('/oauth/revoke', [OAuthServerController::class, 'revoke'])
        ->middleware('throttle:30,1,deamon-mcp-revoke')
        ->name('oauth.revoke');

    // Plugin listing pages (privacy, terms, support) linked from the ChatGPT directory.
    Route::get('/{page}', LegalController::class)
        ->whereIn('page', LegalController::PAGES)
        ->middleware('throttle:120,1,deamon-mcp-legal')
        ->name('legal');

    // Per-IP ceiling before the token check; the per-connection limit is in DeamonMcpGateway.
    Route::match(['GET', 'POST', 'DELETE'], '/mcp', GatewayController::class)
        ->middleware('throttle:600,1,deamon-mcp-ip')
        ->name('gateway');
    Route::match(['GET', 'POST', 'DELETE'], '/', GatewayController::class)
        ->middleware('throttle:600,1,deamon-mcp-ip')
        ->name('gateway.base');
});
