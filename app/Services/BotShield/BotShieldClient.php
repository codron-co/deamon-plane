<?php

namespace App\Services\BotShield;

use App\Models\Site;
use App\Services\Agent\Concerns\RetriesThrottledAgentRequests;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Bot shield ("Bot Koruması") of one CMS over the signed agent:
 * GET/POST /internal/control/v1/bot-shield. Only talks to the site; what an
 * operator asked for and how it ended is kept by BotShieldSwitch.
 */
final class BotShieldClient
{
    use RetriesThrottledAgentRequests;

    public function get(Site $site): BotShieldResult
    {
        return $this->call($site, null, false);
    }

    /**
     * The answer must carry the mode just sent in `plane_mode`; anything else is
     * `not_applied`, so a kill switch never reads as done when it is not.
     */
    public function set(Site $site, BotShieldMode $mode, bool $retryConnection = false): BotShieldResult
    {
        $result = $this->call($site, ['mode' => $mode->wire()], $retryConnection);

        return $result->ok && ($result->state['plane_mode'] ?? null) !== $mode->wire()
            ? BotShieldResult::failure('not_applied')
            : $result;
    }

    /**
     * @param  array{mode: string|null}|null  $payload  null = read
     */
    private function call(Site $site, ?array $payload, bool $retryConnection): BotShieldResult
    {
        if (! $site->hasAgentSecret()) {
            return BotShieldResult::failure('no_agent_secret');
        }

        $baseUrl = $site->resolvedAgentBaseUrl();
        if ($baseUrl === null) {
            return BotShieldResult::failure('no_base_url');
        }

        $url = $baseUrl.ControlPlaneAgentContract::botShieldPath();
        $body = $payload === null ? '' : ControlPlaneAgentContract::encodeJson($payload);

        try {
            $response = $this->sendWithRetry(function () use ($site, $payload, $body, $url): Response {
                $pending = Http::timeout(max(1, (int) config('ops.agent.timeout_seconds', 10)))
                    ->acceptJson()
                    // Signed per attempt: the CMS accepts a nonce once.
                    ->withHeaders(ControlPlaneAgentSignature::headers((string) $site->agent_secret_encrypted, $body)['headers']);

                return $payload === null
                    ? $pending->get($url)
                    : $pending->withBody($body, 'application/json')->post($url);
            }, $retryConnection);
        } catch (ConnectionException) {
            return BotShieldResult::failure('timeout');
        } catch (Throwable) {
            return BotShieldResult::failure('http_error');
        }

        if (in_array($response->status(), [404, 405], true)) {
            return BotShieldResult::failure(BotShieldResult::UNSUPPORTED);
        }

        $json = $response->json();
        if ($response->status() === 422) {
            $error = is_array($json) && is_string($json['error'] ?? null) ? $json['error'] : 'validation_failed';
            $message = is_array($json) && is_string($json['message'] ?? null) ? trim($json['message']) : '';

            return BotShieldResult::failure($message !== '' ? $error.': '.$message : $error);
        }

        if ($response->failed()) {
            return BotShieldResult::failure('http_'.$response->status());
        }

        $state = is_array($json) && ($json['ok'] ?? false) === true ? ($json['bot_shield'] ?? null) : null;

        return is_array($state) && array_key_exists('plane_mode', $state)
            ? BotShieldResult::success($state)
            : BotShieldResult::failure('invalid_response');
    }
}
