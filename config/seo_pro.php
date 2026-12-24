<?php

/*
 * Paid SEO measurements (docs/modules/seo-pro.md). No env values: the keys are entered in the panel
 * and stored encrypted, and nothing here is secret.
 */
return [
    // What a site pays per measurement, out of module_limits seo-pro.credits_monthly.
    'credits' => [
        'keywords' => 5,
        'rank' => 1,
        'backlinks' => 10,
        'map_point' => 1,
        'ai_answer' => 3,
        'pagespeed' => 0,
    ],

    // Dollars booked before the call, rounded up; the real cost replaces them afterwards. Prices of
    // 25.12.2026, sources in the docs.
    'estimates' => [
        'keywords' => ['call' => 0.012, 'row' => 0.00012],
        'rank' => ['call' => 0.022],
        'map_point' => ['call' => 0.002],
        'backlinks' => ['call' => 0.048036, 'row' => 0.000036],
        'pagespeed' => ['call' => 0],
    ],

    // Dollars per million tokens and per web search. `estimate` = two searches, 15,000 tokens in and
    // the whole output limit of 8,000 used.
    // A model that is not listed is booked with `unknown_model_estimate`.
    'engines' => [
        'openai' => [
            'model' => 'gpt-6-luna',
            'prices' => [
                'gpt-6-luna' => ['input' => 0.10, 'output' => 0.50, 'search' => 0.010, 'estimate' => 0.03],
                'gpt-6.1-terra' => ['input' => 1.00, 'output' => 5.00, 'search' => 0.010, 'estimate' => 0.08],
                'chat-latest' => ['input' => 5.00, 'output' => 30.00, 'search' => 0.010, 'estimate' => 0.34],
            ],
        ],
        'gemini' => [
            'model' => 'gemini-3.5-flash-lite',
            'prices' => [
                'gemini-3.5-flash-lite' => ['input' => 0.30, 'output' => 2.50, 'search' => 0.014, 'estimate' => 0.06],
                // Price from 01.01.2027 on; half of it before.
                'gemini-3.8-flash' => ['input' => 1.50, 'output' => 7.50, 'search' => 0.014, 'estimate' => 0.12],
            ],
        ],
        'anthropic' => [
            'model' => 'claude-haiku-5-5',
            'prices' => [
                'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50, 'search' => 0.010, 'estimate' => 0.03],
                'claude-sonnet-5-6' => ['input' => 2.00, 'output' => 10.00, 'search' => 0.010, 'estimate' => 0.14],
            ],
        ],
        'perplexity' => [
            'model' => 'perplexity/sonar',
            // The answer carries the real cost; these are for the estimate only.
            'prices' => [
                'perplexity/sonar' => ['input' => 0.25, 'output' => 2.50, 'search' => 0.0025, 'estimate' => 0.04],
            ],
        ],
    ],
    'unknown_model_estimate' => 0.40,

    // A measurement holds a PHP process for up to 80 seconds and Plane has ten (docker/php-fpm).
    'concurrent_calls' => 3,
    'concurrent_calls_per_site' => 2,

    'site_per_minute' => 60,
    'ip_per_minute' => 1200,
];
