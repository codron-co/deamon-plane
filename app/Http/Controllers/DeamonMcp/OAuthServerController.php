<?php

namespace App\Http\Controllers\DeamonMcp;

use App\Http\Controllers\Controller;
use App\Models\DeamonMcpSetting;
use App\Services\DeamonMcp\DeamonMcpOAuthException;
use App\Services\DeamonMcp\DeamonMcpOAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Browserless OAuth endpoints of the Deamon MCP gateway: discovery (RFC 9728 / RFC 8414),
 * DCR (RFC 7591), token (RFC 6749 + PKCE), revoke (RFC 7009), plus the OpenAI apps domain
 * verification token. No session, cookie or CSRF.
 */
class OAuthServerController extends Controller
{
    public function __construct(
        private readonly DeamonMcpOAuthServer $oauth,
    ) {}

    public function protectedResource(): JsonResponse
    {
        return $this->json($this->oauth->protectedResourceMetadata(), 200, cache: true);
    }

    public function authorizationServer(): JsonResponse
    {
        return $this->json($this->oauth->authorizationServerMetadata(), 200, cache: true);
    }

    public function register(Request $request): JsonResponse
    {
        $input = $request->isJson() ? $request->json()->all() : $request->all();

        try {
            return $this->json($this->oauth->registerClient($input, $request->ip()), 201);
        } catch (DeamonMcpOAuthException $e) {
            return $this->error($e);
        }
    }

    public function token(Request $request): JsonResponse
    {
        $input = $this->tokenInput($request);

        try {
            return match ($input['grant_type'] ?? null) {
                'authorization_code' => $this->json($this->oauth->exchangeCode($input)),
                'refresh_token' => $this->json($this->oauth->refresh($input)),
                null, '' => throw new DeamonMcpOAuthException('invalid_request', 'grant_type is required.'),
                default => throw new DeamonMcpOAuthException('unsupported_grant_type', 'Supported: authorization_code, refresh_token.'),
            };
        } catch (DeamonMcpOAuthException $e) {
            return $this->error($e);
        }
    }

    public function revoke(Request $request): JsonResponse
    {
        try {
            $this->oauth->revoke($this->tokenInput($request));
        } catch (DeamonMcpOAuthException $e) {
            return $this->error($e);
        }

        return $this->json([]);
    }

    public function openaiChallenge(): Response
    {
        $token = trim((string) DeamonMcpSetting::current()->servedChallengeToken());
        if ($token === '') {
            abort(404);
        }

        return response($token, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * Form body (standard) or JSON; a public client may also send client_id in a Basic header.
     *
     * @return array<string, string>
     */
    private function tokenInput(Request $request): array
    {
        $input = $request->isJson() ? (array) $request->json()->all() : $request->request->all();

        $header = (string) $request->header('Authorization', '');
        if (! isset($input['client_id']) && str_starts_with(strtolower($header), 'basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                $input['client_id'] = urldecode(explode(':', $decoded, 2)[0]);
            }
        }

        return array_filter($input, fn ($v) => is_string($v));
    }

    private function error(DeamonMcpOAuthException $e): JsonResponse
    {
        return $this->json($e->toArray(), $e->status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function json(array $data, int $status = 200, bool $cache = false): JsonResponse
    {
        $response = response()->json($data === [] ? (object) [] : $data, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->headers->set('Access-Control-Allow-Origin', '*');

        if ($cache) {
            $response->headers->set('Cache-Control', 'public, max-age=300');
        } else {
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
