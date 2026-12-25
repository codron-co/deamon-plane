# Paid SEO measurements for the sites (Deamon SEO Pro)

Plane holds the accounts of the measurement providers. A CMS site with the add-on **Deamon SEO Pro** (`seo-pro`, needs `seo-plus`) asks Plane over the signed site API for ranks, map results, backlinks, keywords, AI answers and page speed. No provider key ever reaches a site. There is no separate service: Plane makes plain HTTPS calls.

## Settings

Panel: **SEO Pro** (`/seo-pro`). Operators and Super Admins see it; only a Super Admin (`ops.danger`) changes it.

- **Providers** (`seo_pro_providers`, one row each): on/off, key, DataForSEO also a login, answer engines also a model name. Login and key are encrypted at rest and never echoed; blank keeps the stored value. A new key or model clears the last error.
- **Bağlantıyı dene** makes the cheapest call that looks at the key: DataForSEO account data (free, also shows an empty balance), `GET models/{model}` at OpenAI, Gemini and Anthropic, `GET models` at Perplexity (proves the key, not the balance), one performance-only test of `example.com` at PageSpeed (free, up to 45 seconds).
- **Harcama sınırı**, per calendar day in Istanbul: for all sites together (`seo_pro_settings.daily_cap_usd`, default 5) and per site (`site_daily_cap_usd`, default 1, never above the first), so one site cannot use up the day of the others. `0` in either switches everything paid off: the sites see those providers as closed (`not_configured`).
- **Bu ayki kullanım**: calls, credits and dollars per site, and the most its package can cost in a month (see [Worst case](#worst-case)).

Audit: `seo_pro.settings_updated`, `.provider_updated` (names the changed fields, never a value), `.provider_tested`.

**Gemini starts switched off.** Google's terms do not allow grounded results to be cached, analysed, collected by automated means or used to build a database, apart from narrow exceptions ([terms](https://aistudio.google.com/docs/terms)). Scheduled visibility checks do not clearly fit them, so the owner has to decide before turning it on.

## Site API

Prefix `/internal/site/v1/seo-pro`, same signature and order as the search data: IP ceiling, body limit (64 KB), signature, 60 calls a minute per site. Every POST carries `request_id` (UUID) and answers with `credits: {limit, used}`. An unknown field is refused.

| Call | Body | Answer |
|------|------|--------|
| `GET status` | none | `providers`, `credits` (with `resets_at`), `costs` |
| `POST keywords` | `seeds` (1 to 5), `limit` (1 to 200) | `rows`: `keyword`, `volume`, `cpc` (USD), `competition`, `trend` |
| `POST rank` | `keyword`, `device` | `position`, `url`, `title`, `top` (10), `features`, `checked_at` |
| `POST backlinks` | `limit` (1 to 500) | `summary`, `rows`, `truncated` |
| `POST map-point` | `keyword`, `lat`, `lng`, `zoom` (10 to 17), `place_id` or `name` | `position`, `top` (20), `checked_at` |
| `POST ai-answer` | `engine`, `question` | `text`, `sources` (20), `model`, `checked_at` |
| `POST pagespeed` | `url` (https, own host), `strategy` | `scores`, `metrics`, `audits` (30), `checked_at` |

| Status | Code | When |
|--------|------|------|
| 401 | `unauthorized` | Wrong signature |
| 402 | `credits_exhausted` | Not enough credits left this month, or none at all |
| 403 | `addon_required` | The package does not have the module `seo-pro` |
| 409 | `not_configured` | No key, switched off, or a daily cap of 0 |
| 422 | `validation_failed` | Bad or unknown field, foreign address, a `request_id` used for another body, or no proven domain of its own |
| 429 | `rate_limited` | Too many calls, the same `request_id` still running, or no free place (`Retry-After` is set) |
| 502 | `provider_error` | The provider failed, or the site's host could not be checked just now |
| 502 | `no_answer` | An answer engine replied without usable text. No credits, but Plane paid for it; asking again would pay again |
| 503 | `budget_reached` | Daily cap of all sites or of this site. The CMS goes on the next day with the same request ids |

What the numbers mean:

- **rank**: Google Turkey, Turkish, 100 results. The place among organic results; host or `www` must match exactly, a subdomain does not count.
- **map-point**: place among the first 100 non-paid results around the point. With a `place_id` only that id counts; the name alone is compared without case, spaces and punctuation.
- **backlinks**: one link per linking domain, lost ones included. The target covers subdomains, because links to `www` would be missing otherwise. The summary counts live links only. `truncated` is true when the list was full and there was more, when DataForSEO only delivered a part, or when a row was dropped while cleaning. A list shorter than `limit` counts as complete, because the docs do not say whether `total_count` counts domains or links in this mode. Nothing may be called lost by comparing a truncated list.
- **keywords**: DataForSEO picks related words from the same categories, so some are only loosely related.
- Search operators (`site:` and the like) in a keyword are refused: they multiply the price.

## Which host

The site never names its host. For rank and backlinks it is the customer domain of [search-console.md](search-console.md), proven by the host itself (same `SiteSearchHosts`, same proof). `pagespeed` takes addresses on that domain and its `www`; the platform host (`*.testdomain.tr`, `*.sitedemo.tr`) is allowed while it is the site's primary domain, without a proof, because Plane's own DNS answers for it. A site with a platform host only gets 422 for rank and backlinks.

## Credits and money

`seo_pro_calls` is the ledger, one row per measurement; `SeoProLedger` is the only writer.

- **Credits** per site and calendar month in Istanbul, limit in `module_limits` `seo-pro.credits_monthly`. Missing = 0, `null` = unlimited. A site with 0 gets nothing, not even the free page speed. A site without an agreement passes the gate like everywhere else and then has 0. `keywords`, `ai_questions` and `map_keywords` are the CMS's business.
- **Order**: stored answer, provider open, host, free place, reservation, provider. Reserving locks the settings row, so calls at the same time see each other's reservations; the lock is not held during the provider call.
- **Success** settles, **failure** gives the credits back. A call that died is dropped after 150 seconds.
- **Money** is booked with the estimate and then replaced by the real cost: DataForSEO and Perplexity report it, the others are worked out from tokens and searches. If nobody knows whether a failed call was charged (timeout, unreadable answer), the estimate stays.
- **`request_id`**: the same id and body within 24 hours returns the stored answer, also when the provider is off or the credits are used up. After a failed call the same id runs again.
- At most 3 measurements at a time and 2 per site (`config/seo_pro.php`): each holds one of Plane's ten PHP processes for up to 80 seconds.

Kept: answers for 24 hours, usage rows for 13 months (`seo-pro:prune`, hourly). The keyword or question is not stored in the ledger, only a hash of it; the answer may contain it.

## Prices

Read on 25.12.2026, before tax. Credits are in `config/seo_pro.php`.

| Measurement | Credits | Real cost | Per credit |
|---|---|---|---|
| `rank` | 1 | $0.022 (first 10 results $0.004, nine more tens at $0.002) | $0.022 |
| `map_point` | 1 | $0.002 | $0.002 |
| `keywords`, 200 rows | 5 | $0.036 ($0.012 + 200 × $0.00012) | $0.0072 |
| `backlinks`, 100 rows | 10 | $0.0516 ($0.024036 + $0.024 + 100 × $0.000036) | $0.0052 |
| `backlinks`, 500 rows | 10 | $0.0660 | $0.0066 |
| `ai_answer`, OpenAI `gpt-6-luna` | 3 | $0.011 to $0.022 | up to $0.0073 |
| `ai_answer`, Gemini `gemini-3.5-flash-lite` | 3 | $0.018 to $0.035 (5,000 searches a month free) | up to $0.0115 |
| `ai_answer`, Anthropic `claude-haiku-5-5` | 3 | $0.011 to $0.022 | up to $0.0073 |
| `ai_answer`, Perplexity `perplexity/sonar` | 3 | $0.0065 to $0.011 | up to $0.0036 |
| `pagespeed` | 0 | free | |

AI answers are estimates for one search with 8,000 input tokens up to two searches with 15,000, and 800 output tokens. A rank check is the dearest credit. At the default cap of $5 a day all sites together cost at most about $155 in a month of 31 days. 50 keywords checked daily on one device would need 1,500 credits ($33).

### Worst case

The most a full package can cost Plane in a month is the smaller of two numbers:

- all credits spent on the dearest measurement that is open, at its booked estimate: 500 credits as rank checks are **$11.00**;
- the daily cap per site used up on all 31 days: **$31.00** at the default of $1.

So the credits of the add-on (500) cost at most **$11.00** a month with the default models, and an unlimited package at most $31.00. Dearer models change it: an answer of `chat-latest` is booked with $0.34, or $0.113 per credit, and then the cap of $31.00 decides. Failed calls that a provider charged come on top of the credits, never on top of the daily cap. The panel works both numbers out from the current settings.

The CMS spreads its weekly runs over the week, weekday and time worked out from the site's address, so the sites do not all ask on the same day. 50 keywords once a week are about 220 credits a month.

### Output limits

Every engine counts thinking against the output limit and may then stop before the first word ([OpenAI](https://developers.openai.com/api/docs/guides/reasoning.md), [Gemini](https://aistudio.google.com/docs/thinking.md.txt), [Anthropic](https://platform.claude.com/docs/en/build-with-claude/thinking/reference/configuration)). The limit is therefore 8,000 tokens, three times what 6,000 characters need, with thinking off (Haiku 5.5) or at the lowest documented level (Gemini `minimal` or `low`, OpenAI `low`). What still comes back empty is `no_answer`.

Prices change: DataForSEO raised most of these by about 20% on 01.07.2026. The numbers in `config/seo_pro.php` only drive the estimate; the ledger shows what was really charged where the provider says so.

### Sources

- DataForSEO: [errors](https://docs.dataforseo.com/v3/appendix/errors/), [account data](https://docs.dataforseo.com/v3/appendix/user_data/), [keyword ideas](https://docs.dataforseo.com/v3/dataforseo_labs/google/keyword_ideas/live/) ([price](https://dataforseo.com/pricing/dataforseo-labs/dataforseo-google-api)), [organic](https://docs.dataforseo.com/v3/serp/google/organic/live/advanced/) ([price](https://dataforseo.com/pricing/google-serp/google-organic-serp-api)), [maps](https://docs.dataforseo.com/v3/serp/google/maps/live/advanced/) ([price](https://dataforseo.com/pricing/google-serp/google-maps-serp-api)), [backlinks summary](https://docs.dataforseo.com/v3/backlinks/summary/live/) and [list](https://docs.dataforseo.com/v3/backlinks/backlinks/live/) ([price](https://dataforseo.com/pricing/backlinks/backlinks)), [price change and end of the backlinks commitment](https://dataforseo.com/update/pricing-update-in-dataforseo-apis), [locations and languages](https://cdn.dataforseo.com/v3/locations/locations_and_languages_dataforseo_labs_2026_11_02.csv) (Turkey = 2792 "Turkiye", `tr`)
- OpenAI: [web search](https://developers.openai.com/api/docs/guides/tools-web-search.md), [gpt-6-luna](https://developers.openai.com/api/docs/models/gpt-6-luna.md), [prices](https://developers.openai.com/api/docs/pricing.md), [errors](https://developers.openai.com/api/docs/guides/error-codes.md)
- Gemini: [grounding](https://aistudio.google.com/docs/google-search?generate-content=true), [generateContent](https://aistudio.google.com/api-reference/generate-content), [prices](https://aistudio.google.com/docs/pricing.md.txt), [errors](https://aistudio.google.com/docs/troubleshooting.md.txt), [terms](https://aistudio.google.com/docs/terms)
- Anthropic: [web search tool](https://platform.claude.com/docs/en/agents-and-tools/tool-use/web-search-tool), [prices](https://platform.claude.com/docs/en/about-claude/pricing), [errors](https://platform.claude.com/docs/en/api/errors), [model lookup](https://platform.claude.com/docs/en/api/models/retrieve)
- Perplexity: [Agent API](https://docs.perplexity.ai/api-reference/agent-post.md), [web search](https://docs.perplexity.ai/docs/agent-api/tools/web-search.md), [end of Sonar chat completions](https://docs.perplexity.ai/docs/agent-api/migrate-from-sonar/overview.md), [prices](https://docs.perplexity.ai/docs/getting-started/pricing.md)
- PageSpeed Insights: [reference](https://developers.google.com/speed/docs/insights/rest/v5/pagespeedapi/runpagespeed), [API key in a header](https://docs.cloud.google.com/docs/authentication/api-keys-use)

### Check with the first real call

No provider was called while this was built. To look at once the keys are in:

1. PageSpeed: does Google take the key from the `X-Goog-Api-Key` header? Its general guide says so, the PageSpeed page only shows `key=`. If the header were ignored the test button would succeed even with a wrong key.
2. Anthropic: is `TR` accepted as a country? If not, Plane asks again without it.
3. Perplexity: is the model name found, and does the text mark its sources as `[1]` or `[web:1]`? Without marks all search results are sources.
4. DataForSEO: is "no results" (40102) charged? The ledger books what it reports.
5. How long each engine takes. A call is cut off after 70 seconds.

## Offering the add-on

The migration adds **Deamon SEO Pro** as an **internal** add-on at 1,490 TRY a month or 14,900 TRY a year, VAT excluded (`seo-plus` and `seo-pro`, 500 credits, 50 keywords, 10 AI questions, 5 map keywords). To sell it: enter the keys and test them, live CMS module, then a Super Admin turns **Sitelerde gizli** off in **Site paketleri → Eklentiler**. The migration never touches a row that is already there.

### Accounts and keys

| Provider | What is needed |
|---|---|
| DataForSEO | Account with at least $50 deposited; API login and the separate API password from **API Access** |
| OpenAI, Anthropic, Perplexity | API account with paid credit; web search must not be switched off in Anthropic's console |
| Gemini | Billing account (grounding is not in the free tier) and a decision on Google's terms |
| PageSpeed | Google Cloud project with the **PageSpeed Insights API** on, API key restricted to it |

## Files

- `app/Services/SeoPro/`: `SeoPro` (gate, host, order), `SeoProLedger` (credits, money, stored answers), `SeoProInput` (validation), `ProviderRegistry`, `Providers/*` (one adapter each, `ProviderHttp` for the call, `Clean` for foreign text)
- `app/Http/Controllers/Internal/SiteSeoProController.php`, `routes/internal-site-seo-pro.php`
- `app/Http/Controllers/Ops/SeoProSettingsController.php`, `routes/ops/seo-pro.php`, `resources/views/ops/seo-pro/*`
- `config/seo_pro.php`, `lang/{tr,en}/seo_pro.php`, `app/Console/Commands/SeoProPruneCommand.php`
- Tests: `tests/Feature/SeoPro/*`
