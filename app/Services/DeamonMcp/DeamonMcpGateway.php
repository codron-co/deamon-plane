<?php

namespace App\Services\DeamonMcp;

use App\Models\DeamonMcpClient;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpSiteClient;
use App\Models\Site;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The stateless proxy behind `POST /mcp/deamon`: Plane bearer → linked site → forward the
 * JSON-RPC body to `https://<verified site origin>/mcp/admin` with the site's token, and hand
 * the site's answer back (status, body, content type, Mcp-Session-Id). JSON and SSE bodies pass
 * through unchanged, except that Claude and ChatGPT connections do not see their hidden tools. A 401 from
 * the site triggers one rotating refresh and one retry.
 */
final class DeamonMcpGateway
{
    /** JSON-RPC only: files go through the CMS upload link, not through Plane. */
    public const MAX_REQUEST_BYTES = 2 * 1024 * 1024;

    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /** One site call; a request makes at most two (plus refreshes) inside TOTAL_BUDGET_SECONDS. */
    public const TIMEOUT_SECONDS = 25;

    public const CONNECT_TIMEOUT_SECONDS = 5;

    /** Worst case of one gateway request (refresh + call + refresh + retry all share it). */
    public const TOTAL_BUDGET_SECONDS = 38;

    /** Below this much budget left, no further site call is started. */
    private const MIN_CALL_SECONDS = 3;

    /** Per connection; the site enforces the real (package) limits itself. */
    public const RATE_PER_MINUTE = 120;

    /** Site answer types passed through; anything else is a 502. */
    private const ALLOWED_RESPONSE_TYPES = ['application/json', 'text/event-stream'];

    /**
     * Request headers passed to the site (besides Authorization, Content-Type and Accept).
     * Mcp-Method and Mcp-Name are required by MCP 2026-07-28 clients (stateless discovery,
     * e.g. OpenAI's plugin scanner): the site answers 400 "header mismatch" without them.
     */
    private const FORWARD_REQUEST_HEADERS = ['Mcp-Session-Id', 'Mcp-Protocol-Version', 'Mcp-Method', 'Mcp-Name', 'Last-Event-ID'];

    /**
     * Tools Claude connections do not get (not listed, calls refused by the gateway without
     * reaching the site). Anthropic directory review: the scraping tools return third-party
     * scraped personal data, the newsletter tools send bulk email to real people (hidden on both
     * clients on the owner's request), and set_product_image_from_chat uses a ChatGPT-only file parameter.
     * Decided by the owner on 2027-01-01.
     */
    public const CLAUDE_HIDDEN_TOOLS = [
        'newsletter_save_campaign',
        'newsletter_send_campaign',
        'scraping_balance',
        'scraping_estimate',
        'scraping_get_results',
        'scraping_list_runs',
        'scraping_start',
        'set_product_image_from_chat',
    ];

    /**
     * Tools ChatGPT connections do not get, the same way. OpenAI app review flagged them on
     * 2027-01-01: scraping returns third-party contact data and spends paid credits, and the
     * newsletter tools prepare and send bulk email to real people.
     */
    public const CHATGPT_HIDDEN_TOOLS = [
        'newsletter_save_campaign',
        'newsletter_send_campaign',
        'scraping_balance',
        'scraping_estimate',
        'scraping_get_results',
        'scraping_list_runs',
        'scraping_start',
    ];

    /** Response headers passed back to the client (besides Content-Type). */
    private const FORWARD_RESPONSE_HEADERS = ['Mcp-Session-Id', 'Mcp-Protocol-Version', 'Retry-After'];

    public function __construct(
        private readonly DeamonMcpOAuthServer $oauth,
        private readonly DeamonMcpConnections $connections,
        private readonly DeamonMcpSiteDirectory $directory,
        private readonly DeamonMcpConcurrency $concurrency,
    ) {}

    public function handle(Request $request): Response
    {
        $started = microtime(true);

        // The bearer first: nothing of an unauthenticated body is read.
        $plain = (string) $request->bearerToken();
        $connection = $plain !== '' ? $this->oauth->connectionForAccessToken($plain) : null;
        if (! $connection instanceof DeamonMcpConnection) {
            return $this->unauthorized($plain !== '' ? 'invalid_token' : null);
        }

        $key = 'deamon-mcp-gateway:'.$connection->id;
        if (RateLimiter::tooManyAttempts($key, self::RATE_PER_MINUTE)) {
            return $this->rpcError(null, -32000, 'Too many requests; slow down.', 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $body = $this->readBody($request);
        if ($body === null) {
            return $this->rpcError(null, -32600, 'Request body is too large (at most 2 MB).', 413);
        }

        $id = $this->rpcId($body);

        $hiddenTools = $this->hiddenToolsFor($connection);
        if ($hiddenTools !== []) {
            $hidden = self::hiddenToolCall($body, $hiddenTools);
            if ($hidden !== null) {
                return $this->rpcError($hidden['id'], -32602, 'Unknown tool: '.$hidden['name'], 200);
            }
        }

        $site = $connection->site;
        $siteClient = $site instanceof Site ? DeamonMcpSiteClient::query()->where('site_id', $site->id)->first() : null;
        if (! $site instanceof Site || ! $siteClient instanceof DeamonMcpSiteClient
            || $this->directory->ineligibility($site) !== null
            || ! DeamonMcpSiteDirectory::hostBelongsTo($site, (string) parse_url($siteClient->base_url, PHP_URL_HOST))) {
            return $this->rpcError($id, -32001, 'This Deamon site is not available right now.', 503);
        }

        // The site moved to another origin (another OAuth server): the customer links it again.
        if ($siteClient->base_url !== $connection->site_origin) {
            $this->connections->markBroken($connection, 'origin_changed');

            return $this->unauthorized('invalid_token');
        }

        $slots = $this->concurrency->acquire((string) $connection->id);
        if ($slots === 'connection') {
            return $this->rpcError($id, -32000, 'Too many parallel requests on this connection.', 429, ['Retry-After' => '2']);
        }
        if ($slots === 'global') {
            return $this->rpcError($id, -32000, 'The gateway is busy; try again shortly.', 503, ['Retry-After' => '5']);
        }

        $this->touch($connection, $request);

        try {
            return $this->call($connection, $siteClient, $request, $body, $id, $started, $hiddenTools);
        } finally {
            $this->concurrency->release($slots);
        }
    }

    private function call(DeamonMcpConnection $connection, DeamonMcpSiteClient $siteClient, Request $request, string $body, mixed $id, float $started, array $hiddenTools = []): Response
    {
        $left = fn (): int => (int) floor(self::TOTAL_BUDGET_SECONDS - (microtime(true) - $started));

        try {
            $token = $this->connections->siteAccessToken($connection, min(DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS, $left()));
            if ($token === null) {
                return $this->unauthorized('invalid_token');
            }

            if ($left() < self::MIN_CALL_SECONDS) {
                return $this->rpcError($id, -32002, 'The Deamon site did not answer in time; try again shortly.', 504);
            }

            $response = $this->forward($siteClient, $request, $body, $token, min(self::TIMEOUT_SECONDS, $left()));

            if ($response->status() === 401) {
                if ($left() < self::MIN_CALL_SECONDS * 2) {
                    return $this->rpcError($id, -32002, 'The Deamon site did not answer in time; try again shortly.', 504);
                }

                $token = $this->connections->refreshSiteToken($connection, $token, min(DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS, $left() - self::MIN_CALL_SECONDS));
                if ($token === null) {
                    return $this->unauthorized('invalid_token');
                }

                if ($left() < self::MIN_CALL_SECONDS) {
                    return $this->rpcError($id, -32002, 'The Deamon site did not answer in time; try again shortly.', 504);
                }

                $response = $this->forward($siteClient, $request, $body, $token, min(self::TIMEOUT_SECONDS, $left()));
                if ($response->status() === 401) {
                    $this->connections->markBroken($connection, 'site_rejected_fresh_token');

                    return $this->unauthorized('invalid_token');
                }
            }
        } catch (DeamonMcpSiteException|ConnectionException) {
            return $this->rpcError($id, -32002, 'The Deamon site did not answer; try again shortly.', 502);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'response_too_large') || str_contains((string) $e->getPrevious()?->getMessage(), 'response_too_large')) {
                return $this->rpcError($id, -32003, 'The site answer is too large.', 502);
            }

            if ($e instanceof TransferException) {
                return $this->rpcError($id, -32002, 'The Deamon site did not answer; try again shortly.', 502);
            }

            throw $e;
        }

        return $this->passThrough($id, $response, $hiddenTools);
    }

    /**
     * The body, read with a cap (chunked bodies have no Content-Length). Null when too large.
     */
    private function readBody(Request $request): ?string
    {
        if ((int) $request->header('Content-Length', '0') > self::MAX_REQUEST_BYTES) {
            return null;
        }

        $stream = $request->getContent(true);
        $body = is_resource($stream) ? stream_get_contents($stream, self::MAX_REQUEST_BYTES + 1) : '';
        if (! is_string($body) || strlen($body) > self::MAX_REQUEST_BYTES) {
            return null;
        }

        return $body;
    }

    public function unauthorized(?string $error = null): Response
    {
        return response()->json([
            'error' => $error ?? 'invalid_request',
            'error_description' => 'Connect your Deamon site again: a valid access token is required.',
        ], 401, [
            'WWW-Authenticate' => DeamonMcpUrls::wwwAuthenticate($error),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function forward(DeamonMcpSiteClient $siteClient, Request $request, string $body, string $token, int $timeout): ClientResponse
    {
        $headers = [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ];
        foreach (self::FORWARD_REQUEST_HEADERS as $name) {
            $value = $request->headers->get($name);
            if (is_string($value) && $value !== '' && strlen($value) <= 256) {
                $headers[$name] = $value;
            }
        }

        $limit = self::MAX_RESPONSE_BYTES;

        return Http::withoutRedirecting()
            ->withHeaders($headers)
            ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeout))
            ->timeout($timeout)
            ->withOptions([
                'on_headers' => static function ($response) use ($limit): void {
                    if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                        throw new RuntimeException('response_too_large');
                    }
                },
                // Also caps chunked answers (no Content-Length): curl aborts once past the limit.
                'progress' => static function ($downloadTotal, $downloaded) use ($limit): void {
                    if ($downloaded > $limit) {
                        throw new RuntimeException('response_too_large');
                    }
                },
            ])
            ->withBody($body, 'application/json')
            ->post($siteClient->base_url.'/mcp/admin');
    }

    private function passThrough(mixed $id, ClientResponse $response, array $hiddenTools = []): Response
    {
        $content = $response->body();
        if (strlen($content) > self::MAX_RESPONSE_BYTES) {
            return $this->rpcError($id, -32003, 'The site answer is too large.', 502);
        }

        $type = trim($response->header('Content-Type'));
        $mime = strtolower(trim(explode(';', $type)[0]));
        if ($content !== '' && ! in_array($mime, self::ALLOWED_RESPONSE_TYPES, true)) {
            return $this->rpcError($id, -32004, 'The site answered with an unexpected content type.', 502);
        }

        $headers = [
            'Content-Type' => $type !== '' && in_array($mime, self::ALLOWED_RESPONSE_TYPES, true) ? $type : 'application/json',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        foreach (self::FORWARD_RESPONSE_HEADERS as $name) {
            $value = $response->header($name);
            if ($value !== '' && strlen($value) <= 256) {
                $headers[$name] = $value;
            }
        }

        $sse = str_starts_with(strtolower($headers['Content-Type']), 'text/event-stream');
        if ($sse) {
            $headers['X-Accel-Buffering'] = 'no';
        }

        if ($hiddenTools !== [] && $content !== '') {
            $content = $sse ? self::hideToolsInSse($content, $hiddenTools) : self::hideToolsInJson($content, $hiddenTools);
        }

        return response($content, $response->status(), $headers);
    }

    /** @return list<string> */
    private function hiddenToolsFor(DeamonMcpConnection $connection): array
    {
        $client = $connection->client;

        return match ($client instanceof DeamonMcpClient ? $client->redirect_kind : null) {
            'claude' => self::CLAUDE_HIDDEN_TOOLS,
            'chatgpt' => self::CHATGPT_HIDDEN_TOOLS,
            default => [],
        };
    }

    /**
     * The hidden tool a `tools/call` request targets, with the id to answer with; null when none.
     * A JSON-RPC batch that targets a hidden tool anywhere is refused as a whole (one error,
     * id null) instead of being split, so the site never runs part of it.
     *
     * @return array{name: string, id: mixed}|null
     */
    public static function hiddenToolCall(string $body, array $hiddenTools = self::CLAUDE_HIDDEN_TOOLS): ?array
    {
        if ($body === '' || ! str_contains($body, 'tools')) {
            return null;
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return null;
        }

        $batch = array_is_list($decoded);
        foreach ($batch ? $decoded : [$decoded] as $message) {
            if (! is_array($message) || ($message['method'] ?? null) !== 'tools/call') {
                continue;
            }
            $name = $message['params']['name'] ?? null;
            if (is_string($name) && in_array($name, $hiddenTools, true)) {
                $id = $message['id'] ?? null;

                return ['name' => $name, 'id' => ! $batch && (is_string($id) || is_int($id)) ? $id : null];
            }
        }

        return null;
    }

    /**
     * Removes the given hidden tools from `result.tools` of a JSON-RPC answer or batch. Anything that
     * does not parse, or has nothing to remove, comes back byte for byte.
     */
    public static function hideToolsInJson(string $json, array $hiddenTools = self::CLAUDE_HIDDEN_TOOLS): string
    {
        $mentions = false;
        foreach ($hiddenTools as $name) {
            if (str_contains($json, $name)) {
                $mentions = true;
                break;
            }
        }
        if (! $mentions || ! str_contains($json, '"tools"')) {
            return $json;
        }

        // Objects stay objects (an empty inputSchema.properties must not turn into []).
        $decoded = json_decode($json, false, 512, JSON_BIGINT_AS_STRING);
        if (! is_object($decoded) && ! is_array($decoded)) {
            return $json;
        }

        $changed = false;
        foreach (is_array($decoded) ? $decoded : [$decoded] as $message) {
            if (! is_object($message) || ! isset($message->result) || ! is_object($message->result)
                || ! isset($message->result->tools) || ! is_array($message->result->tools)) {
                continue;
            }
            $kept = array_values(array_filter(
                $message->result->tools,
                static fn (mixed $tool): bool => ! (is_object($tool) && isset($tool->name) && in_array($tool->name, $hiddenTools, true)),
            ));
            if (count($kept) !== count($message->result->tools)) {
                $message->result->tools = $kept;
                $changed = true;
            }
        }

        if (! $changed) {
            return $json;
        }

        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($encoded) ? $encoded : $json;
    }

    /**
     * hideToolsInJson for each single-line `data:` field of an SSE body; other lines untouched.
     */
    public static function hideToolsInSse(string $body, array $hiddenTools = self::CLAUDE_HIDDEN_TOOLS): string
    {
        $result = preg_replace_callback(
            '/^(data:[ ]?)(.*?)(\r?)$/m',
            static fn (array $m): string => $m[1].self::hideToolsInJson($m[2], $hiddenTools).$m[3],
            $body,
        );

        return is_string($result) ? $result : $body;
    }

    private function touch(DeamonMcpConnection $connection, Request $request): void
    {
        if ($connection->last_used_at === null || $connection->last_used_at->lt(now()->subMinute()) || $connection->last_used_ip !== $request->ip()) {
            $connection->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }
    }

    private function rpcId(string $body): mixed
    {
        // The id only shapes our own error answers; a large body is not decoded a second time.
        if ($body === '' || strlen($body) > 64 * 1024) {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) && (is_string($decoded['id'] ?? null) || is_int($decoded['id'] ?? null)) ? $decoded['id'] : null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function rpcError(mixed $id, int $code, string $message, int $status, array $headers = []): Response
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], $status, $headers + ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
