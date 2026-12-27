<?php

namespace App\Services\SearchConsole;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Plain Search Console API calls. Knows nothing about sites: the scope is SiteSearchConsole's job. */
final class SearchConsoleClient
{
    private const API = 'https://www.googleapis.com/webmasters/v3';

    private const INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    private const QUOTA_REASONS = ['quotaExceeded', 'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'RATE_LIMIT_EXCEEDED', 'RESOURCE_EXHAUSTED'];

    private const SCOPE_REASONS = ['ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'insufficientPermissions'];

    private const SETUP_REASONS = ['accessNotConfigured', 'SERVICE_DISABLED', ...self::SCOPE_REASONS];

    public function __construct(private readonly GoogleOAuth $oauth) {}

    /**
     * Properties the account may read; an unverified one gives no data.
     *
     * @return list<string>
     */
    public function properties(): array
    {
        $properties = [];
        foreach ($this->rows($this->send('GET', self::API.'/sites'), 'siteEntry') as $entry) {
            $url = $entry['siteUrl'] ?? null;
            $level = $entry['permissionLevel'] ?? null;
            if (is_string($url) && in_array($level, ['siteOwner', 'siteFullUser', 'siteRestrictedUser'], true)) {
                $properties[] = $url;
            }
        }

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    public function query(string $property, array $body): array
    {
        return $this->rows($this->send('POST', self::API.'/sites/'.rawurlencode($property).'/searchAnalytics/query', $body), 'rows');
    }

    /**
     * @return array<string, mixed>
     */
    public function inspect(string $property, string $url): array
    {
        $result = $this->send('POST', self::INSPECT_URL, ['inspectionUrl' => $url, 'siteUrl' => $property])->json('inspectionResult.indexStatusResult');

        return is_array($result) ? $result : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sitemaps(string $property): array
    {
        return $this->rows($this->send('GET', self::API.'/sites/'.rawurlencode($property).'/sitemaps'), 'sitemap');
    }

    /**
     * Submits a sitemap, or submits it again (https://developers.google.com/webmaster-tools/v1/sitemaps/submit).
     *
     * @return bool false when the connection has no write permission; reading works on, so no error is recorded
     */
    public function submitSitemap(string $property, string $url): bool
    {
        $response = $this->authorized('PUT', self::API.'/sites/'.rawurlencode($property).'/sitemaps/'.rawurlencode($url));
        if ($response->successful()) {
            $this->oauth->clearError();

            return true;
        }
        if ($response->status() === 403 && array_intersect($this->reasons($response), self::SCOPE_REASONS) !== []) {
            return false;
        }

        throw $this->problem($response);
    }

    /**
     * @param  array<string, mixed>|null  $body
     *
     * @throws SearchConsoleException
     */
    private function send(string $method, string $url, ?array $body = null): Response
    {
        $response = $this->authorized($method, $url, $body);
        if ($response->successful() && is_array($response->json())) {
            $this->oauth->clearError();

            return $response;
        }

        throw $this->problem($response);
    }

    /**
     * @param  array<string, mixed>|null  $body
     *
     * @throws SearchConsoleException
     */
    private function authorized(string $method, string $url, ?array $body = null): Response
    {
        $response = $this->attempt($method, $url, $body, false);
        if ($response->status() === 401) {
            // The stored token may have been withdrawn early: once more with a new one.
            $response = $this->attempt($method, $url, $body, true);
            if ($response->status() === 401) {
                $this->oauth->markRefused();

                throw SearchConsoleException::notConnected();
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function attempt(string $method, string $url, ?array $body, bool $renew): Response
    {
        $token = $this->oauth->accessToken($renew);

        try {
            $request = Http::withToken($token)->acceptJson()->timeout(25)->connectTimeout(5)->withOptions(['allow_redirects' => false]);

            return match ($method) {
                'GET' => $request->get($url),
                // Google wants no body here.
                'PUT' => $request->send('PUT', $url),
                default => $request->post($url, $body ?? []),
            };
        } catch (ConnectionException) {
            $this->oauth->recordError('unreachable');

            throw SearchConsoleException::google();
        }
    }

    private function problem(Response $response): SearchConsoleException
    {
        $status = $response->status();
        $reasons = $this->reasons($response);

        if ($status === 429 || ($status === 403 && array_intersect($reasons, self::QUOTA_REASONS) !== [])) {
            $this->oauth->recordError('google_quota');

            return SearchConsoleException::rateLimited('Google sorgu sınırı doldu. Biraz sonra yeniden deneyin.');
        }
        if ($status === 403 && array_intersect($reasons, self::SETUP_REASONS) !== []) {
            $this->oauth->recordError('api_disabled');

            return SearchConsoleException::google();
        }
        // The account lost this one property; the connection itself is fine.
        if ($status === 403 || $status === 404) {
            return SearchConsoleException::propertyMissing();
        }

        $this->oauth->recordError('http_'.$status);

        return SearchConsoleException::google();
    }

    /**
     * @return list<string>
     */
    private function reasons(Response $response): array
    {
        return array_values(array_filter([
            $response->json('error.status'),
            ...array_column($this->rows($response, 'error.errors'), 'reason'),
            ...array_column($this->rows($response, 'error.details'), 'reason'),
        ], is_string(...)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Response $response, string $key): array
    {
        $rows = $response->json($key);

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }
}
