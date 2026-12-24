<?php

namespace App\Services\SeoPro;

use App\Models\SeoProProvider;
use App\Services\SeoPro\Providers\AnswerEngine;
use App\Services\SeoPro\Providers\AnthropicEngine;
use App\Services\SeoPro\Providers\DataForSeo;
use App\Services\SeoPro\Providers\GeminiEngine;
use App\Services\SeoPro\Providers\OpenAiEngine;
use App\Services\SeoPro\Providers\PageSpeed;
use App\Services\SeoPro\Providers\PerplexityEngine;
use App\Services\SeoPro\Providers\ProviderCheck;
use App\Services\SeoPro\Providers\SearchData;
use InvalidArgumentException;

/** The adapter for a stored provider account. */
final class ProviderRegistry
{
    public function searchData(SeoProProvider $account): SearchData
    {
        return new DataForSeo($account);
    }

    public function pageSpeed(SeoProProvider $account): PageSpeed
    {
        return new PageSpeed($account);
    }

    public function engine(SeoProProvider $account): AnswerEngine
    {
        return match ($account->slug) {
            'openai' => new OpenAiEngine($account),
            'gemini' => new GeminiEngine($account),
            'anthropic' => new AnthropicEngine($account),
            'perplexity' => new PerplexityEngine($account),
            default => throw new InvalidArgumentException('Not an answer engine: '.$account->slug),
        };
    }

    public function check(SeoProProvider $account): ProviderCheck
    {
        return match ($account->slug) {
            SeoProProvider::DATAFORSEO => new DataForSeo($account),
            SeoProProvider::PAGESPEED => new PageSpeed($account),
            default => $this->engine($account),
        };
    }
}
