# Site assistant: switch and claims

> CMS side: module `site-requests`, `docs/modules/site-requests.md` in the CMS repository ("Asistanın kimliği"). Shapes of every call: [tests/Fixtures/site-assistant-contract.json](../../tests/Fixtures/site-assistant-contract.json), the same bytes in both repositories, each side checks the hash.

A customer writes a request in the CMS panel; the assistant drafts it; the customer publishes. This module decides **where** the assistant may work and gives a worker the **key of one request**. The worker itself (model calls, spend limits) is not here yet.

## Switch

Super Admin only, off by default.

- **One site:** site page → Modules, first line. Opening needs a CMS that reports `site_requests` in its health and has the module on; otherwise the line says "Not supported" or "Module off". Closing always works.
- **All sites:** System (`/settings`) → Site assistant → **Stop all**. The choice per site is kept and comes back with **Run again**.

`AssistantSwitch::allows()` = open for the site and not stopped, read from the database at every step. From the moment of a stop Plane asks for no key and extends none; each open site is told in its own job on the `critical` lane and ends the keys in use. A site that cannot be reached runs out by itself: a key lasts 15 minutes and only Plane can extend it.

`sites.assistant_revision` grows with every change, so a late "on" never beats a newer "off" (the CMS refuses it; "off" is always taken). The health poll repairs differences and confirms a push whose answer got lost. There is no MCP tool for the switch on purpose.

Audit: `site.assistant.enabled`, `site.assistant.disabled`, `site_assistant.stopped`, `site_assistant.resumed`.

## How Plane learns that a request waits

The CMS signals when the customer writes: `POST /internal/site/v1/assistant/waiting`, signed, no content. It sets `sites.assistant_waiting_at` and counts the signal; the mark is taken off only when no signal came while the site was asked. A site that does not answer is left out of `waitingSites()` for 1, 2, 4 … minutes (an hour at most), one through its claims of the day for an hour; a new signal ends the pause, also one that comes while the site is being asked. A lost signal is covered by the health poll that runs anyway (`site_requests.assistant.waiting`). Sites are not polled for requests: once a minute over 65 sites would be about 94,000 PHP requests a day on the shared host, nearly all empty.

## For the worker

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

## Test

```bash
php artisan test --filter=SiteAssistant
```
