# Instagram live check

Tells a CMS site whether its Instagram account is live right now, so the site can offer its admin a ready app notification. Nothing is ever sent by Plane or by itself (CMS side: `docs/modules/app-notifications.md`).

Separate from the [Instagram feed connection](instagram-oauth.md): that one uses Instagram Login with `instagram_business_basic`. The live edge is documented with the permissions of Facebook Login, so this needs its own login, app id and secret, and token.

## What Meta offers

- `GET /{ig-user-id}/live_media` on `graph.facebook.com` lists only videos being broadcast at that moment. Permissions `instagram_basic` and `pages_read_engagement`; when the person got their role on the page through a business portfolio also `ads_read` or `ads_management` ([reference](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/live_media)). `pages_show_list` lists the pages to pick from.
- The Instagram account must be professional (business or creator) and linked to a Facebook Page.
- Accounts of other businesses need Advanced Access: App Review and Business Verification ([overview](https://developers.facebook.com/docs/instagram-platform/overview)). Until then only people with a role on the Meta app can log in.
- A page token got with a long-lived user token has no fixed end; the user token lasts 60 days ([tokens](https://developers.facebook.com/docs/facebook-login/guides/access-tokens/get-long-lived)).
- Limits: 200 calls an hour per user of the app, plus the business use case limits ([rate limiting](https://developers.facebook.com/docs/graph-api/overview/rate-limiting)). A site asks at most 30 times an hour, and only in its hours.

We do not ask for `ads_read`. A page that needs it cannot be connected (`not_readable`).

## Screen

**Instagram → Canlı yayın bağlantısı** (`/instagram-live`), readable by everybody signed in, changed only by a Super Admin (`ops.danger`): Facebook app id and secret (App settings → Basic; the secret is encrypted and never shown again), the addresses for the Meta dashboard, the allowed sites and the switch **Bütün sitelere aç**. While the switch is off only allowed sites can connect. Taking the permission back deletes the connection of the site.

MCP: `get_instagram_live`, `set_instagram_live_site`.

## Login (public routes, no Plane sign-in)

1. The site asks for an address (`/connect` below). It holds a random ticket: single use, 10 minutes, bound to the site and to a return address on one of its own hosts.
2. `GET /instagram-live/connect/{ticket}` binds a state to the browser session (20 minutes, single use) and goes to Facebook with the three permissions.
3. `GET /instagram-live/callback` checks the state, trades the code for a long-lived token, checks that all permissions were given and lists the Instagram accounts of the person's pages.
4. `GET|POST /instagram-live/select`: the person picks the account on a page that names the site, always, even with one account. The tokens wait encrypted in the session.
5. Plane reads the live edge once. Only when that works the connection is stored: the page's token, or the user token when Meta refuses the page's (the reference of the edge names only the user token). The unused token is dropped.

The browser returns with `?canli=connected|denied|error&reason=…`: `missing_permission`, `no_account`, `not_readable`, `rate_limited`, `meta_unavailable`, `not_allowed`, `not_configured`.

## Site API

Prefix `/internal/site/v1/instagram-live`, always `POST`, order as in [push-gateway.md](push-gateway.md). The body names its `purpose` and nothing else is accepted. The site comes from the signature only.

| Call | Body | Answer |
|------|------|--------|
| `/status` | `{"purpose":"instagram-live.status"}` | `{"ok":true,"ready":true,"reason":null,"connection":"none\|connected\|lost","username":null}`; `reason`: `not_configured`, `not_allowed` |
| `/connect` | `{"purpose":"instagram-live.connect","return":"https://…"}` | `{"ok":true,"url":"…","expires_in":600}` |
| `/live` | `{"purpose":"instagram-live.live"}` | `{"ok":true,"live":null}` or `{"ok":true,"live":{"id":"…","started_at":"2026-12-23T18:00:00+00:00"}}` (`started_at` can be `null`) |
| `/disconnect` | `{"purpose":"instagram-live.disconnect"}` | `{"ok":true}` |

| HTTP | `error` |
|------|---------|
| 401 | `unauthorized` |
| 403 | `not_allowed` |
| 409 | `not_connected`, `connection_lost` |
| 422 | `invalid` |
| 429 | `rate_limited` with `retry_after` in seconds |
| 502 | `meta_unavailable` with `retry_after` |
| 503 | `not_configured` |

The answer of `/live`, errors included, is kept for 60 seconds per site. When Meta says the whole app is over its limit (code 4), nobody asks for 15 minutes. `config/ops.php` → `instagram_live` has the quotas.

## End of a connection

- Meta refuses the token (190), a permission (10, 200-299) or the account (100/33): `lost`, token deleted.
- The site disconnects: everything about the account is deleted. The app is also taken out of the person's Facebook settings, unless another site uses the login of the same person.
- `POST /webhooks/instagram-live/deauthorize` and `/data-deletion` (`signed_request`, signed with the **Facebook** app secret): everything about that person is deleted at once and their sites become `lost`. Requests are listed with the ones of the feed connection (`instagram_deletion_requests`, note `facebook_login`).

The token is in no screen, answer, audit row or log. Calls carry it as a header, and messages of connection errors are not logged because they hold the address.

Tables: `instagram_live_settings`, `instagram_live_connections`. Audit: `instagram_live.*`. Tests: `tests/Feature/InstagramLive`.

## Going live

1. Meta app → add **Facebook Login** (or Facebook Login for Business) and enter the addresses of the screen.
2. App settings → Basic: copy the Facebook app id and secret into Plane.
3. Try it with an account whose owner has a role on the Meta app; allow only that site.
4. App Review for `instagram_basic`, `pages_show_list` and `pages_read_engagement`, Business Verification, then the Live mode of the app.
5. Switch **Bütün sitelere aç** on.
