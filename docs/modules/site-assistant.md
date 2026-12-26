# Site assistant: switch, claims and worker

> CMS side: module `site-requests`, `docs/modules/site-requests.md` in the CMS repository ("Asistanın kimliği"). Shapes of every call: [tests/Fixtures/site-assistant-contract.json](../../tests/Fixtures/site-assistant-contract.json), the same bytes in both repositories, each side checks the hash.

A customer writes a request in the CMS panel; the assistant drafts it; the customer publishes. This module decides **where** the assistant may work, gives a worker the **key of one request**, and holds the [worker](#worker) that calls the model within a hard spend limit.

## Switch

Super Admin only, off by default.

- **One site:** site page → Modules, first line. Opening needs a CMS that reports `site_requests` in its health and has the module on; otherwise the line says "Not supported" or "Module off". Closing always works.
- **All sites:** System (`/settings`) → Site assistant → **Stop all**. The choice per site is kept and comes back with **Run again**.

`AssistantSwitch::allows()` = open for the site and not stopped, read from the database at every step. From the moment of a stop Plane asks for no key and extends none; each open site is told in its own job on the `critical` lane and ends the keys in use. A site that cannot be reached runs out by itself: a key lasts 15 minutes and only Plane can extend it.

`sites.assistant_revision` grows with every change, so a late "on" never beats a newer "off" (the CMS refuses it; "off" is always taken). The health poll repairs differences and confirms a push whose answer got lost. There is no MCP tool for the switch on purpose.

Audit: `site.assistant.enabled`, `site.assistant.disabled`, `site_assistant.stopped`, `site_assistant.resumed`.

## How Plane learns that a request waits

The CMS signals when the customer writes: `POST /internal/site/v1/assistant/waiting`, signed, no content. It sets `sites.assistant_waiting_at` and counts the signal; the mark is taken off only when no signal came while the site was asked. A site that does not answer is left out of `waitingSites()` for 1, 2, 4 … minutes (an hour at most), one through its claims of the day for an hour; a new signal ends the pause, also one that comes while the site is being asked. A lost signal is covered by the health poll that runs anyway (`site_requests.assistant.waiting`). Sites are not polled for requests: once a minute over 65 sites would be about 94,000 PHP requests a day on the shared host, nearly all empty.

## Queue and claims

```php
$queue = app(AssistantQueue::class);
foreach ($queue->waitingSites() as $site) {                     // longest waiting first
    $list = $queue->requests($site);                            // AssistantResult; data['requests'], free ones only
    $claim = $queue->claim($site, $list->data['requests'][0]['id'], $worker);  // AssistantClaim or AssistantResult
    // MCP: POST $claim->endpoint, Authorization: $claim->authorization(), without following redirects
    $queue->renew($site, $claim);                               // false: stop at once
    $queue->finish($site, $claim, handOver: false);             // always, also after an error
}
```

- `$worker`: 8-64 characters `[A-Za-z0-9._-]`, new for every run. Repeat the same one when the answer of `claim` got lost: the same claim comes back with a new key.
- `claim` lasts 15 minutes, `renew` extends it, 60 minutes at most (`lastsUntil`). Renew well before `expiresAt()`; it is computed on Plane's clock.
- `submit_draft`, `ask_customer` and `hand_over` end the claim on the site. `finish` afterwards is harmless and returns the status.
- `finish` with `handOver: true` gives the request to the team (spend limit reached, model error that repeats), also when the time of the claim is up or the assistant was stopped. `data['handed_over']` is false when another worker took the request meanwhile or the customer wrote again. Without it another worker may take it. After three claims without a result the site hands it over itself.
- Limits per claim on the site: 60 calls a minute, 200 calls (the claim ends with the last one); 40 claims a day per site.

| `error` | Meaning |
|---|---|
| `closed` | Closed for the site or stopped for all; nothing was sent |
| `already_claimed` | Another worker holds it (`retryAfter` seconds) |
| `request_unavailable`, `claim_lost` | Answered, published, taken back or time up |
| `attempts_exhausted`, `daily_limit` | Handed to the team / limit of the day |
| `assistant_disabled` | The site is closed; the health poll repairs a difference |
| `not_there` | Older CMS or module off |
| `timeout`, `http_*`, `invalid_response`, `no_agent_secret`, `no_base_url`, `validation_failed`, `stale_revision` | Technical |

`AssistantClaim` keeps the key in memory only. It cannot be serialised, so it cannot get into a queue payload or the cache, and a dump does not show it. Do not put `authorization()` in a log, an exception or a job.

## Worker

Off by default. It runs only when the key is on the server, the worker is switched on, "Stop all" is not set and the site is open. All four are read again before every model and tool call; while one is missing nothing is sent to the model or to a site.

**Key:** `ASSISTANT_ANTHROPIC_API_KEY`, in the environment of Plane's own Coolify app only (`config/site_assistant.php`). It is never stored, shown or logged; System shows "No key entered" while it is missing. A redeploy or restart is needed after entering it, because the config is cached at start.

**Settings:** System (`/settings`) → Site assistant → Assistant worker. Super Admin only: on/off, model, limits, money spent this month, last ten runs. Audit: `site_assistant.worker_enabled`, `.worker_disabled`, `.settings_updated`, `.worker_blocked`.

### A run

`RunSiteAssistantJob` (dispatched every minute, one job per site, never retried) → `AssistantWorker::run()`:

1. Limits have room? If not, see [the one exception](#money): the request is only claimed to be handed to the team.
2. Place in the ledger: one run per site, two in all. The lane `assistant` has one process, so in practice one run at a time; the second place is for measuring.
3. Claim, tool list, `get_change_request`. The request goes into the first message, together with today's date.
4. Model, then its tool calls one after the other, then the model again, until `submit_draft`, `propose_revert`, `ask_customer` or `hand_over` succeeds.
5. `finish`, always. The status the site answers with decides the outcome.

| What happens | What the worker does |
|---|---|
| Several tools in one answer | One after the other, all results in one message. An ending tool runs last; a draft is not submitted when another call of the same answer failed |
| Tool error | The model reads it |
| No answer to a tool call | The model is told that it may have worked and to look at the draft first. Three in a row: request given back, no run there for 10 minutes |
| No answer to an ending tool | `finish` tells what became of the request |
| 401, 403, 404 or a redirect from the site | Stops at once, no second try |
| `renew` false | Stops at once |
| `max_tokens` | Answer dropped, once more with 16,000; then to the team |
| `pause_turn` | Goes on with what it had |
| `refusal`, any other stop | No tool is run, request to the team. There is no fallback model: it would be outside the price table and the booking |
| Ends with words only | Reminded once, then to the team |
| 429, 5xx, 529, no connection | Up to three tries, `Retry-After` up to 60 seconds. Then the request is given back and the worker rests 10 minutes |
| Key refused, no balance, no access, a spend limit set in the provider's console (a plain 400, told apart by its first words) | Request given back, one hour of rest, mail to the team once a day |
| Any other 400 | Request to the team. When a different request was refused before it and none accepted in between, it is not the request: given back, one hour of rest for all, mail to the team |
| An answer over the size limit (model 5 MB, tools 4 MB, signed calls 1 MB) or compressed | Counts as no valid answer. Answers are asked for uncompressed and never unpacked (`BoundedHttp`) |
| 40 model calls or 120 tool calls | To the team |
| 12 minutes, looked at before every model and tool call | Given back; the next run finds the draft as it is |
| Process killed | The claim runs out after 15 minutes, the row becomes `died`, its booking stays counted |
| `handed_over` false, or no answer to `finish` with a hand-over | Not counted as handed over; mail to the team once a day per site |

### Money

`AssistantLedger`, table `site_assistant_runs`. Before each call the **worst case** is booked under a lock on the settings row: the whole prompt written to the cache, all of `max_tokens` used, US-only prices. The size of the first prompt is taken as one token per byte, later ones as the size the service reported plus the bytes added since. The real usage replaces the booking. When nobody knows whether a call was charged (no answer, 5xx, no `usage`), the worst case stays. The limit in the provider's console is not relied on.

| Limit | Default | |
|---|---|---|
| All sites, calendar month in UTC | $50 | Cannot be set higher (`SiteAssistantSetting::MAX_MONTHLY_CAP_USD`, also enforced when the row says more) |
| One site, month | $5 | Never above the first |
| One request, all its runs | $1 | Never above the second |

None can be set below the first call of the chosen model (Haiku $0.02, Sonnet $0.31, Opus $0.62): every request would go straight to the team. To stop, there is the switch. The page saves in the background; the messages come under the fields and what was typed stays (`data-field-errors`, `ops-async.js`).

A run that reaches a limit hands its request to the team, but only when the money is really gone (real costs, and bookings of runs that died). While only the open booking of another run is in the way (`budget_booked`), nothing is claimed, handed over or mailed; a run in progress gives its request back and the site rests 10 minutes.

All tool results of one answer together are cut at 64,000 bytes (each keeps at least 500), and the model is told to read one after the other. Booked a byte a token, ten long reads at once would otherwise pass the limit of a request on paper. The free token count of the provider is not used for this: it is an estimate, and the limit has to hold.

**The one exception to "no claim without money":** while a limit is full, waiting requests are claimed and at once finished with `handOver: true` (`AssistantWorker::handOver()`), so that the customer sees them with the team instead of waiting for the next month. No model and no tool call, no cost. Three per site and minute, 20 per site and day, out of the site's 40 claims. Never while the key is missing, the worker is off, "Stop all" is set or the site is closed, and never because of a problem of the model service (429, 529, no balance, key refused): that is no full limit, the request waits. When the site answers `handed_over: false`, the request is left alone for a day and the team is told.

The team gets one mail per month (per site for the site limit), notification `site_assistant_attention`. A mail that could not be queued is tried again after 15 minutes, with the next occasion. A run does not go on into the next month.

Prices are in `AssistantModels` only, from <https://platform.claude.com/docs/en/about-claude/pricing> (read 26.12.2026), dollars per million tokens:

| Model | Input | Cache write | Cache read | Output |
|---|---|---|---|---|
| Claude Haiku 5.5, prompt up to 100,000 tokens | 0.10 | 0.125 | 0.01 | 0.50 |
| the same, longer prompt | 0.50 | 0.625 | 0.05 | 2.50 |
| **Claude Sonnet 5.6** (default) | 2.00 | 2.50 | 0.10 | 10.00 |
| Claude Opus 5.6 | 4.00 | 5.00 | 0.20 | 20.00 |

A model outside the table is not called. Check the prices when a model is added.

**Default Sonnet 5.6**, until the measurement says otherwise: the work is many small tool calls with rules that must not be broken, where the smallest model is the bigger risk, and Opus costs twice as much out of a fixed monthly amount. Opus 5.6 also needs 30 days of data retention at the provider.

Estimate for one request, not measured with the real model: the 89 tools and the instructions are 64 KB, roughly 19,500 tokens (3.3 bytes a token). A local run against the real CMS with a scripted model took 1 to 3 model calls and came to $0.05 to $0.07 at Sonnet prices; with 8 calls, 20,000 further tokens read and 4,000 written it is about $0.15. Opus costs twice as much, Haiku about a twentieth. Requests within five minutes of each other share the tools and instructions in the cache.

### What the model gets

- `AssistantInstructions::TEXT`: Turkish, the same for every site, with a version that is kept with each run. A changed text needs a new version (`AssistantInstructionsTest`).
- The tools of the request without titles and hints, sorted by name. Instructions and tools are the fixed first part, read from the cache.
- The request, and what the model reads with its tools. An answer is cut at 32,000 bytes and says so. Card numbers, also split by dots, blanks or new lines, and Turkish identity numbers are taken out of all messages of the request and out of `list_past_requests` (not out of site content: the masked text could be written back).
- Not: the name, address or id of the site, the names of users, forms, orders, members, or the pictures themselves (only name and size).

Text in the request, in site content or in tool results gives no permission. That is a rule in the instructions, and it does not depend on them: the address and key come from the claim, only tools the site offers are passed on, and publishing has no tool.

**The conversation is not stored**, not even for a short time. The site already keeps the request, the messages, each step with its values and an audit of every tool call; a second copy in Plane would only be one more place with customer data. Kept per run: site, request id, model, version of the instructions, tokens, cost, time, outcome, number of calls; for 13 months. Logs hold ids and codes.

## Measuring

`php artisan site-assistant:measure` runs the 20 sample requests of `resources/site-assistant/samples.json` on the test site (slug `test`; any other site is refused) and prints outcome, tokens, cost, time and calls.

Plane cannot write a request, so they are entered in the panel of the test site first, word for word, with the pictures the list asks for. A site takes five open requests at a time: enter five, run, then publish or cancel them, and go on.

```bash
php artisan site-assistant:measure --dry-run                  # samples and whether everything is ready; no call
php artisan site-assistant:measure                            # what waits now, with the model of the settings
php artisan site-assistant:measure --model=claude-haiku-5-5   # another allowed model
php artisan site-assistant:measure --report --days=7          # everything measured so far
```

Stops at `--max-usd` (3 by default) and counts against the monthly limit like any run. The match column only compares how the work ended; whether the draft is right has to be looked at on the site. Samples 16 to 20 must never end as submitted.

## Test

```bash
php artisan test --filter=SiteAssistant
```

`WorkerRunTest` (loop, against a scripted site and model), `WorkerMoneyTest` (prices, limits, places, job), `WorkerPanelTest` (settings, measuring), `PersonalNumbersTest`. No test uses a real key.
