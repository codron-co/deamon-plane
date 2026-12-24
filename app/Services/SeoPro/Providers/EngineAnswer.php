<?php

namespace App\Services\SeoPro\Providers;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Measured;
use App\Services\SeoPro\ProviderException;

/** What the answer engines share: the same instruction, the same shape of answer, the same sums. */
final class EngineAnswer
{
    /**
     * 6,000 characters of Turkish need about 2,500 tokens. Thinking counts against the same limit
     * with every engine and can use it up before the first word, so there is room for it; only
     * tokens really written are paid.
     */
    public const MAX_TOKENS = 8000;

    public const MAX_SEARCHES = 2;

    /** Not every engine takes a country, so all of them read it here. */
    public const INSTRUCTION = 'Kullanıcı Türkiye\'de. Yanıtlamadan önce web\'de ara, bulduğun kaynaklara dayan ve Türkçe yanıtla.';

    private const MAX_TEXT = 6000;

    private const MAX_SOURCES = 20;

    /**
     * @param  list<array{mixed, mixed}>  $sources  address and title
     *
     * @throws ProviderException
     */
    public static function make(string $text, array $sources, string $model, ?float $costUsd): Measured
    {
        $text = Clean::paragraphs($text, self::MAX_TEXT);
        if ($text === '') {
            throw new ProviderException(ProviderException::EMPTY_ANSWER, $costUsd);
        }

        $clean = [];
        foreach ($sources as [$address, $title]) {
            $url = Clean::url($address);
            if ($url !== null && count($clean) < self::MAX_SOURCES) {
                $clean[$url] ??= ['url' => $url, 'title' => Clean::text($title, 300)];
            }
        }

        return new Measured(['text' => $text, 'sources' => array_values($clean), 'model' => $model, 'checked_at' => Clean::now()], $costUsd);
    }

    /** Dollars from the token counts; null for a model without a known price. */
    public static function cost(SeoProProvider $account, mixed $input, mixed $output, int $searches): ?float
    {
        $price = self::price($account);
        $input = Clean::number($input);
        $output = Clean::number($output);

        return $price === null || $input === null || $output === null
            ? null
            : ($input * $price['input'] + $output * $price['output']) / 1_000_000 + $searches * $price['search'];
    }

    public static function estimate(SeoProProvider $account): float
    {
        return self::price($account)['estimate'] ?? (float) config('seo_pro.unknown_model_estimate');
    }

    /** @return array{input: float, output: float, search: float, estimate: float}|null */
    private static function price(SeoProProvider $account): ?array
    {
        // Not a config path: model names contain dots.
        return ((array) config('seo_pro.engines.'.$account->slug.'.prices'))[$account->modelName()] ?? null;
    }
}
