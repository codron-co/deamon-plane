<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;

/** Google PageSpeed Insights API v5. */
final class PageSpeed implements ProviderCheck
{
    private const API = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';

    private const CATEGORIES = ['PERFORMANCE', 'ACCESSIBILITY', 'BEST_PRACTICES', 'SEO'];

    /** Screenshots included. */
    private const MAX_BYTES = 12_000_000;

    /** Answered as `metrics` already. */
    private const METRICS = [
        'lcp_ms' => 'largest-contentful-paint',
        'cls' => 'cumulative-layout-shift',
        'tbt_ms' => 'total-blocking-time',
        'fcp_ms' => 'first-contentful-paint',
        'si_ms' => 'speed-index',
    ];

    public function __construct(private readonly SeoProProvider $account) {}

    /** There is no cheaper call that looks at the key: one small page, performance only. */
    public function check(): void
    {
        $this->run('https://example.com/', 'desktop', ['PERFORMANCE'], 45);
    }

    /** @throws ProviderException */
    public function measure(string $url, string $strategy): Measured
    {
        $answer = $this->run($url, $strategy, self::CATEGORIES, ProviderHttp::TIMEOUT);
        $result = is_array($answer['lighthouseResult'] ?? null) ? $answer['lighthouseResult'] : throw new ProviderException('invalid_response');
        $code = $result['runtimeError']['code'] ?? 'NO_ERROR';
        if ($code !== 'NO_ERROR') {
            throw new ProviderException('page_failed');
        }

        $score = static function (string $category) use ($result): ?int {
            $score = Clean::number($result['categories'][$category]['score'] ?? null, 1);

            return $score === null ? null : (int) round($score * 100);
        };
        $audits = is_array($result['audits'] ?? null) ? $result['audits'] : [];
        $metrics = [];
        foreach (self::METRICS as $name => $id) {
            $value = Clean::number($audits[$id]['numericValue'] ?? null, 1e7);
            $metrics[$name] = $value === null ? null : ($name === 'cls' ? round($value, 4) : (int) round($value));
        }

        return new Measured([
            'scores' => [
                'performance' => $score('performance'),
                'accessibility' => $score('accessibility'),
                'best_practices' => $score('best-practices'),
                'seo' => $score('seo'),
            ],
            'metrics' => $metrics,
            'audits' => self::failed($audits),
            'checked_at' => Clean::now(),
        ], 0.0);
    }

    /**
     * What did not pass, worst first.
     *
     * @param  array<mixed>  $audits
     * @return list<array{id: string, title: string, description: string, score: float|null, display_value: string|null}>
     */
    private static function failed(array $audits): array
    {
        $failed = [];
        foreach (Clean::rows($audits) as $audit) {
            $id = $audit['id'] ?? null;
            $title = Clean::text($audit['title'] ?? null, 200);
            $score = Clean::number($audit['score'] ?? null, 1);
            if (! is_string($id) || preg_match('/\A[a-z0-9-]{1,80}\z/', $id) !== 1 || $title === null || $score === null || $score >= 0.9 || in_array($id, self::METRICS, true)) {
                continue;
            }
            $failed[] = [
                'id' => $id,
                'title' => $title,
                'description' => Clean::text($audit['description'] ?? null, 600) ?? '',
                'score' => $score,
                'display_value' => Clean::text($audit['displayValue'] ?? null, 120),
            ];
        }
        usort($failed, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        return array_slice($failed, 0, 30);
    }

    /**
     * @param  list<string>  $categories
     * @return array<mixed>
     */
    private function run(string $url, string $strategy, array $categories, int $timeout): array
    {
        // Google wants the category repeated; http_build_query would number it.
        $query = http_build_query(['url' => $url, 'strategy' => strtoupper($strategy), 'locale' => 'tr'])
            .implode('', array_map(static fn (string $category): string => '&category='.$category, $categories));

        try {
            // The key goes into a header, so no address in a log or an error can contain it.
            return ProviderHttp::send(self::API.'?'.$query, ['X-Goog-Api-Key' => (string) $this->account->secret], null, $timeout, self::MAX_BYTES);
        } catch (ProviderException $exception) {
            throw new ProviderException($exception->error === 'http_500' ? 'page_failed' : $exception->error);
        }
    }
}
