<?php

/*
 * Site assistant worker (docs/modules/site-assistant.md). The key lives in the server's environment
 * only: it is not stored, shown or logged. Prices, models and limits are code or panel settings.
 */
return [
    'api_key' => env('ASSISTANT_ANTHROPIC_API_KEY'),
];
