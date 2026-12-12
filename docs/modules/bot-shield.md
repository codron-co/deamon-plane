# Bot Koruması (bot shield): filo anahtarı

> CMS tarafı: `bot-shield` modülü. Agent ucu: `GET`/`POST /internal/control/v1/bot-shield`. Turnstile'dan ([turnstile.md](turnstile.md)) ayrıdır: Turnstile formları, bu modül site trafiğini korur.

Plane tek sitede ya da bütün canlı sitelerde kipi değiştirir. Kapatma anahtarı budur: gerçek ziyaretçi engellenirse önce o sitede `observe` ya da `off`, sorun yaygınsa `--all`.

| Kip | Ne olur |
|---|---|
| `off` | Koruma yok |
| `observe` | Yalnız sayılır, kimse durdurulmaz |
| `enforce` | Botlar durdurulur |
| `auto` | Plane seçimi kalkar (CMS'e `null` gider), site sahibinin ayarı geçerli olur |

## Komut

```bash
php artisan bot-shield:mode observe --site=test
php artisan bot-shield:mode off --all --dry-run   # siteleri listeler, istek atmaz, kayıt değiştirmez
php artisan bot-shield:mode off --all
```

`--site` ya da `--all` zorunlu, ikisi birden olmaz. `--all` canlı siteleri (`active`, `deploying`) sırayla gezer: `ops.bot_shield.batch_size` (5) sitede bir `batch_pause_seconds` (5) sn durur. Sonunda site başına tablo basar; en az bir `FAILED` varsa çıkış kodu 1, yanlış kullanımda 2. `not in this version` (404: eski CMS) ve `skipped` (agent anahtarı yok) başarısız sayılmaz ama tabloda görünür.

## Panel

Site → Altyapı → Bot Koruması. Kart, sekme açılınca CMS'ten okunur (`ops-lazy-panels.js`); sayfa siteyi beklemez. Durdurulan = son 24 saatin `challenge` + `visitor_limit` + `bot_limit` + `bot_block` + `bot_fake` sayısı (`challenge`, kontrol sayfası gören ve sonra geçen ziyaretçiyi de içerir); `observe` kipinde `would_challenge` + `would_block` gösterilir. Kip seçimi onay penceresinden sonra hemen gönderilir, kart yerinde yenilenir.

## MCP

- `get_bot_shield` (read): `site` ile CMS'ten canlı durum; `site` olmadan her canlı sitenin son gönderim sonucu (siteye istek atmaz, `ops.write`).
- `set_bot_shield` (write, siteyi güncelleyebilen): tek site, hemen.
- `set_bot_shield_fleet` (danger belirteci + Super Admin + `confirmed: true`): bütün canlı siteler, kuyruktan.

Eski CMS `supported: false` döner, hata değildir.

## Nasıl çalışır

`BotShieldClient` imzalı isteği atar; cevaptaki `plane_mode` gönderilen kip değilse `not_applied` sayılır. `BotShieldSwitch` istenen kipi `sites.bot_shield_mode`'a, sonucu `bot_shield_pushed_at` / `_push_failed_at` / `_push_error` sütunlarına yazar; site başına kilit vardır. `PushBotShieldModeJob` kipi taşımaz, gönderirken sütundan okur: geç kalan yeniden deneme yeni seçimi ezemez. 60/180/600 sn arayla denenir; `cms_too_old`, `no_agent_secret`, `no_base_url`, `validation_failed` yeniden denenmez.

`ok` cevabı CMS'in kipi kaydettiğini gösterir; web sunucusuna bir dakika içinde uygulanır (`applied_at`, `apply_error`). Eski sürümde kalan site yükseltilince kip kendiliğinden gönderilmez: komutu yeniden çalıştırın.

Audit: `site.bot_shield.mode_changed`, `site.bot_shield.mode_failed`, `bot_shield.fleet_requested`.

## Test

```bash
php artisan test --filter=BotShield
```
