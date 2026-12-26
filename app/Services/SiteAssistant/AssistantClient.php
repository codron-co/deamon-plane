<?php

namespace App\Services\SiteAssistant;

use App\Models\Site;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Signed calls to the assistant endpoints of one CMS. Shapes: tests/Fixtures/site-assistant-contract.json,
 * the same file as in the CMS repository. Whether a call may be made is decided by AssistantSwitch.
 */
final class AssistantClient
{
    use RetriesThrottledAgentRequests;

    private const REFUSALS = [
        'assistant_disabled', 'request_unavailable', 'already_claimed', 'attempts_exhausted', 'daily_limit', 'claim_lost', 'stale_revision', 'validation_failed',
    ];

    /** Answers of these endpoints are small lists and codes. */
    private const MAX_BYTES = 1_000_000;

    private const ID = '/\A[0-9A-Za-z]{26}\z/';

    private const TOKEN = '/\Adasc_[A-Za-z0-9]{32,96}\z/';

    /** Data: `enabled`, `revision`, `waiting`. */
    public function configure(Site $site, bool $enabled, int $revision): AssistantResult
    {
        return $this->read($this->call($site, '/configure', ['action' => 'assistant.configure', 'enabled' => $enabled, 'revision' => $revision]), 'assistant', static fn (array $row): ?array => is_bool($row['enabled'] ?? null) && is_int($row['revision'] ?? null) && is_int($row['waiting'] ?? null)
            ? ['enabled' => $row['enabled'], 'revision' => $row['revision'], 'waiting' => $row['waiting']]
            : null);
    }

    /** Data: `requests`, a list of `id`, `status`, `waiting_since`, `claims_used`, `claimed_until`. */
    public function requests(Site $site): AssistantResult
    {
        return $this->read($this->call($site, '/requests', null), 'requests', static function (array $rows): array {
            $requests = [];
            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['id'] ?? null) && preg_match(self::ID, $row['id']) === 1 && in_array($row['status'] ?? null, ['new', 'drafting'], true)) {
                    $requests[] = [
                        'id' => $row['id'],
                        'status' => $row['status'],
                        'waiting_since' => is_string($row['waiting_since'] ?? null) ? $row['waiting_since'] : null,
                        'claims_used' => is_int($row['claims_used'] ?? null) ? $row['claims_used'] : 0,
                        'claimed_until' => is_string($row['claimed_until'] ?? null) ? $row['claimed_until'] : null,
                    ];
                }
            }

            return ['requests' => $requests];
        });
    }

    /** Data: `id`, `token`, `expires_in`, `max_expires_in`. */
    public function claim(Site $site, string $request, string $worker): AssistantResult
    {
        return $this->read($this->call($site, '/claim', ['action' => 'assistant.claim', 'request' => $request, 'worker' => $worker]), 'claim', static fn (array $row): ?array => ($row['request'] ?? null) === $request
            && is_string($row['id'] ?? null) && preg_match(self::ID, $row['id']) === 1
            && is_string($row['token'] ?? null) && preg_match(self::TOKEN, $row['token']) === 1
            && is_int($row['expires_in'] ?? null) && is_int($row['max_expires_in'] ?? null)
            ? ['id' => $row['id'], 'token' => $row['token'], 'expires_in' => $row['expires_in'], 'max_expires_in' => $row['max_expires_in']]
            : null);
    }

    /** Data: `expires_in`. */
    public function renew(Site $site, string $claim, string $worker): AssistantResult
    {
        return $this->read($this->call($site, '/renew', ['action' => 'assistant.renew', 'claim' => $claim, 'worker' => $worker]), 'claim', static fn (array $row): ?array => ($row['id'] ?? null) === $claim && is_int($row['expires_in'] ?? null)
            ? ['expires_in' => $row['expires_in']]
            : null);
    }

    /** Data: `status` of the request afterwards and `handed_over`: it is with the team now. */
    public function finish(Site $site, string $claim, string $worker, bool $handOver): AssistantResult
    {
        return $this->read($this->call($site, '/finish', ['action' => 'assistant.finish', 'claim' => $claim, 'worker' => $worker, 'hand_over' => $handOver]), 'request', static fn (array $row): ?array => is_string($row['status'] ?? null) && preg_match('/\A[a-z_]{1,16}\z/', $row['status']) === 1 && is_bool($row['handed_over'] ?? null)
            ? ['status' => $row['status'], 'handed_over' => $row['handed_over']]
            : null);
    }

    /**
     * @param  callable(array<mixed>): (array<string, mixed>|null)  $pick  null: the answer is not the agreed one
     */
    private function read(AssistantResult $answer, string $key, callable $pick): AssistantResult
    {
        if (! $answer->ok) {
            return $answer;
        }
        $data = is_array($answer->data[$key] ?? null) ? $pick($answer->data[$key]) : null;

        return $data === null ? AssistantResult::failure('invalid_response') : AssistantResult::success($data);
    }

    /** @param  array<string, mixed>|null  $payload  null = GET */
    private function call(Site $site, string $path, ?array $payload): AssistantResult
    {
        if (! $site->hasAgentSecret()) {
            return AssistantResult::failure('no_agent_secret');
        }
        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return AssistantResult::failure('no_base_url');
        }

        $url = $baseUrl.ControlPlaneAgentContract::SITE_ASSISTANT_PATH.$path;
        $body = $payload === null ? '' : ControlPlaneAgentContract::encodeJson($payload);
        try {
            $response = $this->sendWithRetry(function () use ($site, $payload, $body, $url): Response {
                $pending = BoundedHttp::limit(Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10))), self::MAX_BYTES)
                    ->acceptJson()
                    ->withoutRedirecting()
                    // Signed per attempt: the CMS accepts a nonce once.
                    ->withHeaders(ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body)['headers']);

                return $payload === null ? $pending->get($url) : $pending->withBody($body, 'application/json')->post($url);
            });
        } catch (ConnectionException) {
            return AssistantResult::failure('timeout');
        } catch (Throwable) {
            return AssistantResult::failure('http_error');
        }

        $json = json_decode(BoundedHttp::body($response), true);
        if (in_array($response->status(), [409, 422], true) && is_array($json) && in_array($json['error'] ?? null, self::REFUSALS, true)) {
            return AssistantResult::failure(
                $json['error'],
                is_int($json['retry_after'] ?? null) ? max(0, $json['retry_after']) : null,
                is_int($json['revision'] ?? null) ? ['revision' => $json['revision']] : [],
            );
        }

        return match (true) {
            in_array($response->status(), [404, 405], true) => AssistantResult::failure(AssistantResult::NOT_THERE),
            $response->status() !== 200 => AssistantResult::failure('http_'.$response->status()),
            ! is_array($json) || ($json['ok'] ?? false) !== true => AssistantResult::failure('invalid_response'),
            default => AssistantResult::success($json),
        };
    }
}
