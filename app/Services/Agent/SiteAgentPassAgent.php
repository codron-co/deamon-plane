<?php

namespace App\Services\Agent;

use App\Models\Site;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Agent passes (CMS `agent_pass` capability): a one-time browser link that opens a
 * Turnstile-free session for an agent on a network outside the trusted IP list.
 *
 * The issued `url` carries a single-use secret (10 minutes). It is returned to the
 * caller only: never logged, never stored, never written to an audit row. Error
 * reasons are built from status codes and CMS error codes, never from the body.
 */
final class SiteAgentPassAgent
{
    use RetriesThrottledAgentRequests;

    public const TTL_MIN = 5;

    public const TTL_MAX = 720;

    public const TTL_DEFAULT = 480;

    /**
     * @return array{ok: bool, pass: array{url: string, id: string|null, link_expires_at: string|null, expires_at: string|null}|null, error: string|null}
     */
    public function issue(Site $site, int $ttlMinutes, ?string $label): array
    {
        $result = $this->call($site, 'POST', ControlPlaneAgentContract::agentPassPath(), ['ttl_minutes' => $ttlMinutes, 'label' => $label]);
        if (! $result['ok']) {
            return ['ok' => false, 'pass' => null, 'error' => $result['error']];
        }

        $pass = $result['json']['pass'] ?? null;
        if (! is_array($pass) || ! is_string($pass['url'] ?? null) || ! str_starts_with($pass['url'], 'https://')) {
            return ['ok' => false, 'pass' => null, 'error' => 'invalid_response'];
        }

        return ['ok' => true, 'pass' => [
            'url' => $pass['url'],
            'id' => self::str($pass['id'] ?? null),
            'link_expires_at' => self::str($pass['link_expires_at'] ?? null),
            'expires_at' => self::str($pass['expires_at'] ?? null),
        ], 'error' => null];
    }

    /**
     * @return array{ok: bool, passes: list<array<string, string|null>>, error: string|null}
     */
    public function list(Site $site): array
    {
        $result = $this->call($site, 'GET', ControlPlaneAgentContract::agentPassPath(), null);
        if (! $result['ok']) {
            return ['ok' => false, 'passes' => [], 'error' => $result['error']];
        }

        $passes = [];
        foreach ((array) ($result['json']['passes'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            // Whitelisted fields only: a url or token in a list row is never passed on.
            $passes[] = [
                'id' => self::str($row['id'] ?? null),
                'label' => self::str($row['label'] ?? null),
                'created_at' => self::str($row['created_at'] ?? null),
                'expires_at' => self::str($row['expires_at'] ?? null),
                'used_at' => self::str($row['used_at'] ?? null),
                'last_seen_at' => self::str($row['last_seen_at'] ?? null),
            ];
        }

        return ['ok' => true, 'passes' => $passes, 'error' => null];
    }

    /**
     * @param  array{id: string}|array{all: true}  $target
     * @return array{ok: bool, revoked: int|null, error: string|null}
     */
    public function revoke(Site $site, array $target): array
    {
        $result = $this->call($site, 'POST', ControlPlaneAgentContract::agentPassRevokePath(), $target);
        if (! $result['ok']) {
            return ['ok' => false, 'revoked' => null, 'error' => $result['error']];
        }

        $revoked = $result['json']['revoked'] ?? null;

        return ['ok' => true, 'revoked' => is_int($revoked) ? $revoked : null, 'error' => null];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array{ok: bool, json: array<string, mixed>, error: string|null}
     */
    private function call(Site $site, string $method, string $path, ?array $payload): array
    {
        if (! $site->hasAgentSecret()) {
            return $this->failure('no_agent_secret');
        }

        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return $this->failure('no_base_url');
        }

        if ($site->reportedDeamonVersion() !== null && ! $site->supportsAgentPass()) {
            return $this->failure('cms_too_old');
        }

        $body = $payload === null ? '' : ControlPlaneAgentContract::encodeJson($payload);
        $signed = ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body);
        $url = $baseUrl.$path;

        try {
            $response = $this->sendWithRetry(function () use ($method, $signed, $body, $url): Response {
                $pending = Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    ->withHeaders($signed['headers']);

                return $method === 'GET'
                    ? $pending->get($url)
                    : $pending->withBody($body, 'application/json')->post($url);
            });
        } catch (ConnectionException) {
            return $this->failure('timeout');
        } catch (Throwable) {
            return $this->failure('http_error');
        }

        if (in_array($response->status(), [404, 405], true)) {
            return $this->failure('cms_too_old');
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || ($json['ok'] ?? false) !== true) {
            $error = is_array($json) && is_string($json['error'] ?? null) ? Str::limit($json['error'], 64, '') : null;
            if ($error !== null && $response->status() === 422 && is_string($json['message'] ?? null) && trim($json['message']) !== '') {
                $error .= ': '.Str::limit(trim($json['message']), 200, '…');
            }

            return $this->failure($error ?? ($response->failed() ? 'http_'.$response->status() : 'invalid_response'));
        }

        return ['ok' => true, 'json' => $json, 'error' => null];
    }

    /**
     * @return array{ok: false, json: array<string, mixed>, error: string}
     */
    private function failure(string $reason): array
    {
        return ['ok' => false, 'json' => [], 'error' => $reason];
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
