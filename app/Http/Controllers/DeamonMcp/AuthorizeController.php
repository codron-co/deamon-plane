<?php

namespace App\Http\Controllers\DeamonMcp;

use App\Http\Controllers\Controller;
use App\Models\DeamonMcpAuthorization;
use App\Models\DeamonMcpClient;
use App\Models\DeamonMcpSiteClient;
use App\Models\Site;
use App\Services\DeamonMcp\DeamonMcpConnections;
use App\Services\DeamonMcp\DeamonMcpOAuthException;
use App\Services\DeamonMcp\DeamonMcpOAuthServer;
use App\Services\DeamonMcp\DeamonMcpSiteDirectory;
use App\Services\DeamonMcp\DeamonMcpSiteException;
use App\Services\DeamonMcp\DeamonMcpSiteOAuth;
use App\Services\DeamonMcp\DeamonMcpUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Customer-facing half of the gateway OAuth flow (no Plane login):
 *
 * 1. `GET /oauth/deamon/authorize` — ChatGPT's request; the customer types their site address.
 * 2. `POST /oauth/deamon/authorize/{authorization}` — Plane finds the site among its own sites and
 *    sends the browser to the site's consent page as an OAuth client (PKCE, state).
 * 3. `GET /oauth/deamon/site-callback` — the site's answer; Plane stores the site tokens
 *    (encrypted) and returns its own code to ChatGPT.
 *
 * No Plane session: the pending request is bound to the browser by its own random cookie
 * (`deamon_mcp_binding`, path `/deamon`, HttpOnly, SameSite=Lax), so other products on the
 * shared host never see a Plane cookie and a cross-site POST cannot carry the binding. The form
 * also carries an HMAC of binding + request id instead of Laravel's CSRF token.
 */
class AuthorizeController extends Controller
{
    public const COOKIE = 'deamon_mcp_binding';

    private const COOKIE_PATH = '/deamon';

    public function __construct(
        private readonly DeamonMcpOAuthServer $oauth,
        private readonly DeamonMcpSiteDirectory $directory,
        private readonly DeamonMcpSiteOAuth $siteOAuth,
        private readonly DeamonMcpConnections $connections,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $this->useBrowserLocale($request);
        $params = $request->query();

        try {
            [$client, $redirect] = $this->oauth->resolveClientAndRedirect($params);
        } catch (DeamonMcpOAuthException $e) {
            return $this->errorPage($e->getMessage(), 400);
        }

        try {
            $validated = $this->oauth->validateAuthorizationParams($params);
        } catch (DeamonMcpOAuthException $e) {
            $state = is_string($params['state'] ?? null) ? $params['state'] : null;

            return redirect()->away(DeamonMcpOAuthServer::redirectWith($redirect, [
                'error' => $e->error,
                'error_description' => $e->getMessage(),
                'state' => $state,
            ]));
        }

        $binding = $this->binding($request);
        $authorization = $this->oauth->createPending($client, $redirect, $validated, $binding);

        return $this->form($authorization, $binding)->withCookie($this->bindingCookie($request, $binding));
    }

    public function submit(Request $request, string $authorization): Response|RedirectResponse
    {
        $this->useBrowserLocale($request);

        $pending = $this->pending($request, $authorization);
        $binding = (string) $request->cookies->get(self::COOKIE, '');
        $formToken = $request->input('_form');
        if (! $pending instanceof DeamonMcpAuthorization || ! $pending->client instanceof DeamonMcpClient
            || ! is_string($formToken) || ! hash_equals(self::formToken($binding, $pending->id), $formToken)) {
            return $this->errorPage(__('deamon_mcp.public.expired'), 400);
        }

        $address = $request->input('site');
        if (! is_string($address) || trim($address) === '' || strlen($address) > 255) {
            return $this->form($pending, $binding, '', __('deamon_mcp.public.address_required'), 422);
        }

        $site = $this->directory->find($address);
        if (! $site instanceof Site) {
            return $this->form($pending, $binding, $address, __('deamon_mcp.public.not_found'), 422);
        }

        try {
            $siteClient = $this->directory->siteClient($site);
            $this->siteOAuth->ensureRegistered($siteClient);
        } catch (DeamonMcpSiteException $e) {
            $message = in_array($e->reason, ['site_unreachable', 'registration_failed'], true)
                ? __('deamon_mcp.public.site_unreachable')
                : __('deamon_mcp.public.not_found');

            return $this->form($pending, $binding, $address, $message, 422);
        }

        $state = Str::random(48);
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $pending->forceFill([
            'site_id' => $site->id,
            'site_state_hash' => DeamonMcpOAuthServer::hash($state),
            'site_code_verifier' => $verifier,
        ])->save();

        return redirect()->away($this->siteOAuth->authorizeUrl($siteClient, $state, $challenge));
    }

    public function siteCallback(Request $request): Response|RedirectResponse
    {
        $this->useBrowserLocale($request);

        $state = $request->query('state');
        $pending = is_string($state) && $state !== '' && strlen($state) <= 256
            ? DeamonMcpAuthorization::query()->where('site_state_hash', DeamonMcpOAuthServer::hash($state))->first()
            : null;

        if (! $pending instanceof DeamonMcpAuthorization || ! $this->isOpen($request, $pending)) {
            return $this->errorPage(__('deamon_mcp.public.invalid_state'), 400);
        }

        $site = $pending->site;
        $client = $pending->client;
        $siteClient = $site instanceof Site ? DeamonMcpSiteClient::query()->where('site_id', $site->id)->first() : null;
        if (! $site instanceof Site || ! $client instanceof DeamonMcpClient || ! $siteClient instanceof DeamonMcpSiteClient) {
            return $this->errorPage(__('deamon_mcp.public.invalid_state'), 400);
        }

        // RFC 9207: the answer must come from the site's own authorization server.
        $iss = $request->query('iss');
        if (is_string($iss) && $iss !== '' && rtrim($iss, '/') !== $siteClient->base_url) {
            return $this->errorPage(__('deamon_mcp.public.invalid_state'), 400);
        }

        $verifier = (string) $pending->site_code_verifier;
        // One answer per request: the state cannot be replayed.
        $pending->forceFill(['site_state_hash' => null, 'site_code_verifier' => null])->save();

        $error = $request->query('error');
        if (is_string($error) && $error !== '') {
            return $this->backToClient($pending, ['error' => $error === 'access_denied' ? 'access_denied' : 'server_error']);
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '' || strlen($code) > 256 || $verifier === '') {
            return $this->errorPage(__('deamon_mcp.public.invalid_state'), 400);
        }

        try {
            $tokens = $this->siteOAuth->exchangeCode($siteClient, $code, $verifier);
        } catch (DeamonMcpSiteException $e) {
            $this->connections->auditSite('deamon_mcp.site_exchange_failed', $site, [
                'reason' => $e->reason,
                'site_error' => $e->siteError,
            ], $request->ip());

            if ($e->siteError === 'invalid_client') {
                $siteClient->forceFill(['client_id' => null, 'registered_at' => null])->save();
            }

            // The CMS explains a full package (connection limit) in Turkish: show it to Turkish
            // browsers, a plain English reason to everyone else.
            $refused = $e->siteError === 'invalid_grant' && $e->getMessage() !== 'token_failed';
            $message = match (true) {
                $refused && App::getLocale() === 'tr' => $e->getMessage(),
                $refused => __('deamon_mcp.public.site_refused'),
                default => __('deamon_mcp.public.site_unreachable'),
            };

            return $this->errorPage($message, 502, DeamonMcpOAuthServer::redirectWith($pending->redirect_uri, [
                'error' => 'access_denied',
                'state' => $pending->client_state,
            ]));
        }

        $connection = $this->connections->create($site, $client, $siteClient->base_url, $tokens, $pending->scope, $request->ip());
        $code = $this->oauth->issueCode($pending, $connection);

        return redirect()->away(DeamonMcpOAuthServer::redirectWith($pending->redirect_uri, [
            'code' => $code,
            'state' => $pending->client_state,
        ]));
    }

    /**
     * Turkish for browsers that prefer Turkish or send no preference (existing customers),
     * English for everyone else.
     */
    private function useBrowserLocale(Request $request): void
    {
        $preferred = $request->getLanguages()[0] ?? null;

        App::setLocale($preferred === null || str_starts_with(strtolower($preferred), 'tr') ? 'tr' : 'en');
    }

    private function form(DeamonMcpAuthorization $authorization, string $binding, string $address = '', ?string $error = null, int $status = 200): Response
    {
        return response()->view('deamon-mcp.authorize', [
            'authorization' => $authorization,
            'formToken' => self::formToken($binding, $authorization->id),
            'requester' => DeamonMcpOAuthServer::requesterLabel($authorization->redirect_uri),
            'trusted' => DeamonMcpOAuthServer::isTrustedRedirect($authorization->redirect_uri),
            'address' => $address,
            'error' => $error,
        ], $status, $this->noStore());
    }

    /**
     * @param  array<string, string|null>  $params
     */
    private function backToClient(DeamonMcpAuthorization $pending, array $params): RedirectResponse
    {
        $pending->forceFill(['expires_at' => now()])->save();

        return redirect()->away(DeamonMcpOAuthServer::redirectWith($pending->redirect_uri, $params + ['state' => $pending->client_state]));
    }

    private function pending(Request $request, string $id): ?DeamonMcpAuthorization
    {
        if (! Str::isUlid($id)) {
            return null;
        }

        $pending = DeamonMcpAuthorization::query()->find($id);

        return $pending instanceof DeamonMcpAuthorization && $this->isOpen($request, $pending) ? $pending : null;
    }

    private function isOpen(Request $request, DeamonMcpAuthorization $pending): bool
    {
        $binding = $request->cookies->get(self::COOKIE);

        return $pending->code_hash === null
            && $pending->expires_at->isFuture()
            && is_string($binding) && $binding !== ''
            && hash_equals($pending->session_hash, DeamonMcpOAuthServer::hash($binding));
    }

    private function binding(Request $request): string
    {
        $binding = $request->cookies->get(self::COOKIE);

        return is_string($binding) && preg_match('/\A[A-Za-z0-9]{40}\z/', $binding) === 1 ? $binding : Str::random(40);
    }

    private function bindingCookie(Request $request, string $binding): Cookie
    {
        $secure = $request->isSecure() || str_starts_with(DeamonMcpUrls::base(), 'https://');

        return new Cookie(self::COOKIE, $binding, now()->addMinutes(DeamonMcpOAuthServer::PENDING_TTL_MINUTES + 5),
            self::COOKIE_PATH, null, $secure, true, false, Cookie::SAMESITE_LAX);
    }

    public static function formToken(string $binding, string $authorizationId): string
    {
        return hash_hmac('sha256', 'deamon-mcp-form|'.$authorizationId.'|'.$binding, (string) config('app.key'));
    }

    private function errorPage(string $message, int $status, ?string $returnUrl = null): Response
    {
        return response()->view('deamon-mcp.error', ['message' => $message, 'returnUrl' => $returnUrl], $status, $this->noStore());
    }

    /**
     * @return array<string, string>
     */
    private function noStore(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex'];
    }
}
