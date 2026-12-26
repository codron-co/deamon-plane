# Site orders (self-service sites)

A customer who pays in the shop (sitehemen.com) gets a site without manual work, and loses access when the payments end. Nothing here takes money: the shop does, and tells Plane over a signed webhook.

**Everything is off until a Super Admin turns it on** (`site_order_settings.enabled`, panel: Site siparişleri → Sipariş ayarları). Off means: the webhook records nothing (503), the jobs return at once, no customer mail is sent. Sites without an order and CoMail subscriptions are never touched, on or off.

## Tables

- `site_order_settings`: one row. Switch, webhook secret (encrypted, never shown again), domain of the addresses, starter theme, other themes a cart may choose, packages on sale, VAT rate, support address, renewal address, Cloudflare account.
- `site_orders`: the order, before and after its site exists. `order_no`, `host` and `site_id` are unique.
- `site_order_payments`: one row per payment and the period it bought. `payment_no` is unique.

## States

| State | Meaning | Goes to |
|-------|---------|---------|
| `launching` | being built | `active`, or `failed` when a step stops |
| `failed` | a step has an error; the panel shows it | `launching` with "Yeniden dene" |
| `active` | open and paid | `grace` at the end of the period |
| `grace` | period over, site open for 7 more days | `active` on payment, `suspended` after 7 days |
| `suspended` | site stopped, data kept | `active` on payment |
| `closed` | the site was deleted by hand | none; it is never built again |

`deletion_pending_at` is only a mark on a suspended order after 30 days, with a mail to the operators. **Nothing deletes data automatically.**

## Building

`LaunchSiteJob` runs `SiteLauncher`; `AdvanceSiteOrdersJob` sends it again every minute while an order is `launching`, so a killed worker or a Plane deploy only costs time. One lock per order. Each step first looks at what exists:

1. `create_site`: site (channel `beta`), address and agreement (`enforce`), written in one transaction with the link to the order.
2. `provision`: the normal `SiteProvisioner`. A retry uses the same site and the same Coolify app.
3. `address`: signed health answer at `https://<name>.<domain>`.
4. `theme`: starter theme, or an allowed wish of the cart (below).
5. `admin_invite`: admin without a password; the site mails the link to choose one. An invitation that did not go out is sent again to the same admin.
6. `welcome_mail`: from Plane's software mail.

The address comes before the theme because Plane reaches the site agent through it. A step that only waits is given up after 2 hours and shown as an error. A new site is a draft: visitors see the maintenance page until the customer publishes it.

Hosts given out by an order use the zone's `*` record (`SharedDnsZones`): no A record of their own and no CoMail records. Other hosts on the same zone are not affected.

## Theme and modules of the cart

`meta.theme` and `meta.modules` are stored as wishes and never refuse an order.

- **Modules**: information only. The package decides which modules open and what it costs.
- **Theme**: used when it is the starter theme or ticked in the settings, and in Plane's theme catalog. Otherwise the starter theme is installed and the order says why (`theme_fallback`: `not_allowed` or `not_in_catalog`).
- Without a starter theme in the settings the order stops at the theme step with a clear error.

## Periods

`RunSiteOrderBillingJob`, daily at 09:10: reminder 7 days and 1 day before the end, mail at the end, suspension 7 days later, deletion mark 30 days after that. When the first look comes more than 36 hours late (the switch was off), the 7 days start that day. A mail that fails is tried again the next day and shown on the order.

- A payment before or during grace continues from the old end. After a suspension the new period starts on the day of payment.
- Suspending uses `SiteLifecycle::deactivate`: the container stops, so the address shows no maintenance page.
- Only a site this order stopped is started by a payment (`stopped_site`). A site an operator stopped stays stopped, and one an operator opened by hand is not stopped again.
- A stop or start that fails is shown on the order, mailed to the operators once and tried every 10 minutes.

A renewal costs the list price of the package the site has on that day. Special prices, discounts and add-ons of the agreement are not part of it.

## Webhook contract

`POST https://<plane>/webhooks/site-orders`, `Content-Type: application/json`, body up to 32 KB, 60 requests a minute per IP. Without a stored secret the address answers 404.

### Signature

| Header | Value |
|--------|-------|
| `X-Site-Order-Timestamp` | Unix time in seconds, at most 300 seconds off |
| `X-Site-Order-Nonce` | 8 to 128 characters of `A-Z a-z 0-9 . _ -`, new for every request, also for a retry |
| `X-Site-Order-Signature` | lowercase hex HMAC-SHA256 of `<timestamp>.<nonce>.<raw body>` with the shared secret |

Sign exactly the bytes that are sent. The secret has at least 32 characters.

```php
$body = json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$time = (string) time();
$nonce = bin2hex(random_bytes(16));
$signature = hash_hmac('sha256', $time.'.'.$nonce.'.'.$body, $secret);
```

### Order number

`order_no` and `payment_no`: 3 to 64 characters, `A-Z a-z 0-9 . _ -`, starting with a letter or digit.

- One `order_no` is one site, for good. A cart with two sites sends two orders with their own numbers (`SH-1042-1`, `SH-1042-2`) and their own payment numbers.
- Every later payment of that site carries the same `order_no` and a new `payment_no`.
- `ELLE-` is reserved for sites opened in the panel. `order.renewed` accepts such a number.
- The same `order_no` with the same `payment_no`, package, period, amount, currency and customer email is a repeat and answers 200. With anything else in those fields it is a conflict.

### `order.paid`

| Field | Required | Rule |
|-------|----------|------|
| `event` | yes | `order.paid` |
| `order_no`, `payment_no` | yes | see above |
| `package` | yes | slug (or id) of a package ticked in the settings: `site-olusturucu`, `site-olusturucu-pro` |
| `period` | yes | `monthly` or `yearly` |
| `amount` | yes | what was paid, **VAT included**, at most two decimals, string or number |
| `currency` | yes | currency of the package, `TRY` |
| `customer.name`, `customer.email` | yes | up to 160 and 190 characters |
| `customer.phone` | no | digits, `+ ( ) . -` and spaces |
| `site.name` | yes | up to 160 characters |
| `site.subdomain` | no | wanted name; cleaned up, made from `site.name` when empty; a taken or reserved name gets `-2`, `-3`… |
| `site.domain` | no | the customer's own domain, only recorded |
| `meta.theme` | no | wanted theme id |
| `meta.modules` | no | list of module names |

Plane compares `amount` with its own record: `price of the package × (1 + VAT)`, to the kuruş. The price in the request is never used for anything else. Unknown fields are ignored.

```http
POST /webhooks/site-orders HTTP/1.1
Content-Type: application/json
X-Site-Order-Timestamp: 1798194000
X-Site-Order-Nonce: 5f0c1d7e9a3b4c2d8e6f7a1b2c3d4e5f
X-Site-Order-Signature: e35e0895fc403ad4b150c82bee2e034088608166fc9146dc138519956e068b9e

{"event":"order.paid","order_no":"SH-1042","payment_no":"PAY-88213","package":"site-olusturucu","period":"monthly","amount":"418.80","currency":"TRY","customer":{"name":"Ayşe Örnek","email":"ayse@example.com","phone":"+90 555 000 00 00"},"site":{"name":"Ayşe Çiçekçilik","subdomain":"ayse-cicek"},"meta":{"theme":"baslangic","modules":["blog","forms"]}}
```

(Signed with the example secret `example-secret-example-secret-32`.)

```json
{"ok": true, "duplicate": false, "order_no": "SH-1042", "status": "launching", "address": "https://ayse-cicek.sitehemen.com", "period_end": "2027-01-25T10:00:00+03:00"}
```

`address` is final once the site is built; it changes only if another site takes the name before that.

### `order.renewed`

`event`, `order_no`, `payment_no`, `period`, `amount`, `currency`, with the same rules. `period` may differ from the one before.

### Answers

| Status | `error` | Meaning | Send again? |
|--------|---------|---------|-------------|
| 201 | | order recorded, building starts | no |
| 200 | | renewal recorded, or a repeat (`duplicate: true`) | no |
| 401 | `unauthorized` | signature, time or nonce | after fixing |
| 404 | none | no secret stored in Plane | later |
| 404 | `order_not_found` | renewal of an unknown order | no |
| 409 | `order_conflict` | order number stored with other data | no |
| 409 | `payment_conflict` | payment number used before | no |
| 409 | `order_closed` | the site of the order is gone | no |
| 413 | `body_too_large` | over 32 KB | no |
| 422 | `validation_failed` | missing or wrong field, listed in `errors` | after fixing |
| 422 | `package_unavailable`, `price_missing`, `amount_mismatch` | not on sale, no price, other amount | no, needs a person |
| 422 | `address_unavailable` | no free name found | with another name |
| 429 | | too many requests | after `Retry-After` |
| 503 | `closed` | sales are off, nothing was recorded | later (`Retry-After`), same order number, new nonce |

A signed order that is refused with 4xx is money without a site: it is written to the activity list (`site_order.rejected`), except for `validation_failed`. The shop should keep every order until it gets 200 or 201.

## Panel

Only the packages ticked in the settings are sold. They may be internal (`is_internal`): that keeps them off the package screens of the sites and does not stop an order.

Super Admin only (`ops.packages`): list with search and status filter, detail with steps, payments, "Yeniden dene" and "Ödeme gir", opening a site by hand (no payment is recorded), settings. The switch can only be turned on when the secret, a priced package, the starter theme, the software mail and a Coolify connection are there.

Audit: `site_order.received`, `.opened`, `.rejected`, `.launched`, `.step_failed`, `.retried`, `.renewed`, `.grace_started`, `.suspended`, `.deletion_pending`, `.access_failed`, `.closed`, `.settings_updated` (never the secret).
