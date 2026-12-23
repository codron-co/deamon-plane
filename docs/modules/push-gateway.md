# Push gateway of the mobile apps

Plane holds the Apple (APNs) and Google (FCM) keys of the sites' mobile apps. A site sends a notification to Plane over the signed site API; Plane hands it to Apple or Google. No push key ever reaches a site.

Two screens, both readable by everybody signed in, both changed only by a Super Admin (`ops.danger`):

- **Site page → Altyapı → Mobil uygulama**: the app record of that site.
- **Mobil bildirim** (`/push-gateway`): keys, the stop switch, counts of the last 7 days.

## App record

`site_mobile_apps`, one row a site: iOS bundle, Apple team, Android package, SHA-256 signing fingerprints, supported tabs (`shop`, `favorites`, `counter`, `cart`, `info`, `account`), push on/off and the keys it uses (Apple live, Apple test, Google).

- The app a site sends to is read from this row only. An app id in a request is ignored.
- The same bundle or package on a second site is refused, because both sites could then notify its users. For a test site a Super Admin ticks the permission box (`allow_shared`); over MCP it is the separate tool `share_site_app` (`danger` token, `confirmed: true`). The audit row holds `allow_shared` and `shared_with`.
- An Apple key must belong to the Apple team in the record.

Saving sends the identity to the CMS: `POST /internal/control/v1/site-app/configure` with `ios_bundle_id`, `apple_team_id`, `android_package`, `android_sha256`, `supported_tabs`. All five go every time; `null` clears one. Keys and the push switch are not sent. The outcome is shown on the card and can be repeated there. A CMS without this endpoint answers 404 (`cms_too_old`); after every finished deploy `ConfigureSiteAppJob` sends a record the CMS does not hold yet, so an updated site gets it by itself.

## Keys

`push_credentials`: kind (`apns`, `fcm`), a name, environment (`production`, `sandbox`, `all`; Apple only), last 4 characters of the key id, and the encrypted secret. One key can serve many apps.

- A key only comes in, as a file: `.p8` with key id and team id, or the service account JSON. It is checked on saving (EC P-256; the needed JSON fields and an RSA key).
- It never comes out: not on a screen, in an answer, an audit row, a log line or MCP.
- **Replace** swaps the key under every app that uses it. **Delete** works only when no app uses it.

Setting it up:

1. Apple Developer → Keys → new key with *Apple Push Notifications service*. The `.p8` can be downloaded once. Apple's newer keys can be limited to one environment or to some apps: pick the same environment in Plane.
2. Firebase → Project settings → Service accounts → *Generate new private key*. The Android app must be in the same project.
3. Plane → **Mobil bildirim** → add both. Then pick them in the app record of the site and allow notifications.

Audit: `push_gateway.key_added`, `.key_replaced`, `.key_deleted`, `.paused`, `.resumed`, `site.app.updated`.

## Site API

Prefix `/internal/site/v1/push`. Order: body limit (256 KB), site signature, 120 calls a minute per site. Sites share IP addresses, so signed requests have no ceiling per IP. Requests with a wrong signature are counted per IP, whatever site they claim to be: after 60 a minute they get 429, and a correctly signed one still passes. The signature does not cover the address, so the body names its `purpose`.

`POST /status`, body `{"purpose":"push.status"}`:

```json
{"ok":true,"apps":{"ios":"co.example.app","android":null},
 "ready":{"ios":{"production":true,"sandbox":false},"android":{"production":false}},
 "problems":{"ios":null,"android":"not_configured"}}
```

`problems` is `null`, `not_configured` or `push_disabled`. iOS has no problem when at least one environment is ready.

`POST /send`:

```json
{"purpose":"push.send","request_id":"uuid","platform":"ios","environment":"production",
 "notification":{"id":"42","title":"…","body":"…","url":"/urunler","expires_at":1798000000,"collapse_id":"n-42"},
 "devices":["token"]}
```

At most 100 devices. Android has only `production`. The answer has one row for every device, by position:

```json
{"ok":true,"results":[{"i":0,"status":"sent","reason":"","gone_since":null,"retry_after":null}]}
```

| Status | Meaning for the site |
|--------|----------------------|
| `sent` | Apple or Google accepted it |
| `gone` | Delete the device, unless it registered again after `gone_since` (unix seconds) |
| `retry` | Try later, after `retry_after` minutes, **with a new `request_id`** |
| `failed` | Not sent; do not repeat |
| `misconfigured` | Key, project or app id is wrong; every device would fail |

| HTTP | `error` |
|------|---------|
| 401 | `unauthorized` |
| 403 | `app_not_registered`, `site_inactive`, `push_disabled` (this app or the whole gateway) |
| 409 | `in_progress` |
| 422 | `invalid`, `request_mismatch` |
| 429 | `rate_limited`, with `retry_after` in seconds |
| 503 | `not_configured` |

Active, deploying and "last deploy failed" sites may send; draft, stopped and archived ones get `site_inactive`.

### Repeated calls

`push_requests` binds the request id of a site to a hash of the message and devices and keeps the result for 24 hours. The same call gets the same answer, `retry` rows included. While it runs a second one gets `in_progress`. When the process died while sending, nobody knows who got the message: after 60 seconds the rows become `failed` / `Interrupted` and nothing is sent again. Refusals (4xx, 503) are not kept.

Device tokens and texts are neither stored nor logged. `push_daily_counts` has numbers only: site, day, platform, status, reason (90 days).

### Limits

`config/ops.php` → `push`: `site_per_minute`, `forged_per_minute`, `concurrent_sends`, `concurrent_sends_per_site`. A call can hold a PHP process for some 20 seconds when Apple or Google is slow, so only 4 sends run at once and only 2 of one site; the next one gets `rate_limited` with 5 seconds.

## Apple

HTTP/2, one ES256 token for every process, used for 45 minutes and never renewed within 20. Payload and headers are the ones the CMS used to send itself. 410 and `BadDeviceToken` → `gone`; 429 and `ExpiredProviderToken` → `retry` after 1 minute; 5xx → `retry` after 15; other 403 and a wrong topic → `misconfigured`; the rest → `failed`.

## Google

HTTP v1. The access token is kept encrypted in the cache. `data.url` and `data.nid` are strings. `restricted_package_name` is the package of the record, so Google refuses a token of another app. `UNREGISTERED` → `gone`; 429 and 5xx → `retry`; refused account or unknown project → `misconfigured` (or `failed` for that device when others in the call got through). `SENDER_ID_MISMATCH` and a token of another package → `failed`, only that device.

`INVALID_ARGUMENT` can mean a bad token or a bad request. It counts as `gone` only when another device of the same call got the message (the request was fine) or when Google names the token as the invalid part. Otherwise it is `failed`, so a mistake of ours never deletes devices.
