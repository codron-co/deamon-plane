# Tema veri paketi volume'u (`deamon-theme-data`)

`storage/app/theme-data/{tema}` (kurulu temaların `sync.json`, `data/`, `content/` dosyaları) kalıcı volume değildi: her deploy siliyordu, sonra `deamon:theme-sync` "sync.json tanımlı değil" diyordu. Bu runbook volume'u mevcut sitelere ekler ve yeni siteler için açar.

Kod: `ThemeDataVolume`, `ops:theme-data-volume`, `FillThemeDataJob`. Test: `ThemeDataVolumeTest`, `ProvisionDockerImageTest`.

## Sıra

1. **CMS imajı.** Entrypoint `storage/app/theme-data`'yı `www-data`'ya devreder ve health `theme_data` bildirir. Volume daha eski bir imajla takılırsa dizin root sahipli kalır: tema kurma/güncelleme ve veri ZIP'i yükleme yazamaz. `attach` bu yüzden `theme_data` bildirmeyen siteyi atlar.
2. **Plane.** CMS'ten önce ya da sonra çıkabilir: yeni siteye volume verme kapalı gelir (`DEAMON_THEME_DATA_VOLUME`, 7. adım).
3. **Yedek betiği.** `tools/ops/backup/deamon-hetzner-yedek.sh` volume adlarını tek tek sayar; sunucudaki kopya (`/usr/local/bin/deamon-hetzner-yedek.sh`) güncellenmezse yeni volume yedeklenmez.
4. **Ekle** (`attach`). Deploy başlatmaz, site etkilenmez.
5. **Sonraki deploy** volume'u boş takar. Ayrı deploy turu gerekmez, sıradaki yayın yeter. `release.sh` zaten hedef imajda olan siteyi atlar: yeni commit yoksa site Plane'den yeniden deploy edilir.
6. **Doldur** (`fill`). Site volume'u takılı bildirince Plane kendisi yapar.
7. **Yeni siteler.** Bütün kanalların (alpha ve beta) en yeni imajı `theme_data` bildirdikten sonra Plane'de `DEAMON_THEME_DATA_VOLUME=true` yapılır (Plane yeniden deploy ister). O güne kadar açılan siteler volume'suz kurulur; `attach --all` onları da alır.

## Komutlar (Plane container'ında)

```bash
php artisan ops:theme-data-volume status --all                      # yalnız okur
php artisan ops:theme-data-volume attach izyem-test                 # kuru çalışma
php artisan ops:theme-data-volume attach izyem-test --apply
php artisan ops:theme-data-volume attach --all --channel=beta --apply
php artisan ops:theme-data-volume fill izyem-test --apply           # elle / yeniden
php artisan ops:theme-data-volume fill --all --apply                # yalnız bekleyenler
```

`attach` sonuçları (kuru çalışmada `would_` ile başlar): `added`; `marked` (volume zaten var ya da compose dosyasından gelecek, yalnız doldurma işareti kondu); `attached` / `compose` (yapılacak bir şey yok); `cms_too_old` (health'te `theme_data` yok, önce yeni imaj); `error`. Yeniden çalıştırmak güvenlidir.

Eski compose uygulaması kaldıysa volume CMS'in `docker-compose.coolify.yml` dosyasından gelir; `attach --apply` yalnız işaretler, doldurma diğerleri gibi kendiliğinden olur.

## Doldurma

`attach` siteyi `theme_data_fill_pending_at` ile işaretler. Olağan sağlık turu (5-15 dakikada bir) işaretli bir sitede `mounted: true` görünce `FillThemeDataJob`'ı bir kez kuyruğa atar. Deploy olayına bağlı değildir: kanal değişikliği, ilk deploy, `release.sh` ya da Coolify'dan başlatılan deploy fark etmez. İş kurulu her tema (Plane satırları + CMS'in bildirdiği aktif tema) için `POST /themes/data-install` `{theme_id, only_if_missing: true}` gönderir. CMS paketi `themes/.control-plane-git/{tema}` kopyasından alır; tema dosyasına ve veritabanına dokunmaz, yerinde duran paketi ezmez. Sitenin tema senkronu kilidi doluysa CMS 409 döner, site beklemede kalır.

| Temanın kaynağı (`package`) | Ne olur |
|---|---|
| `theme` (eski birleşik düzen: `themes/{id}/sync.json` var) | Kopyalanmaz, git kopyası olsa bile; paket kalıcı `themes` volume'unda duruyor, oradan okunur |
| `git` | Paket git kopyasından kurulur |
| `missing` (ZIP ile yüklenmiş ya da verisi olmayan repo) | Doldurulamaz. `theme_data_fill_error`'a yazılır, `status` `!` ile listeler, denetim kaydı `site.theme_data_filled` → `no_source` |
| `installed` | Dokunulmaz |

İstekten sonra health yeniden okunur: volume takılı ve aktif temanın paketi `installed` (eski düzende `theme`) görünmeden site dolmuş sayılmaz. Deploy sırasında isteği eski container karşılarsa site böylece beklemede kalır.

**Elle `fill`, deploy bitmeden çalıştırılmaz:** istek kapanmakta olan eski container'a gidebilir, paket volume'a yazılmaz. Önce deploy'un bittiğini ve `status` satırında `mounted=yes` olduğunu gör.

CMS kilitliyse, cevap vermiyorsa, dolum doğrulanamadıysa ya da volume yazılamıyorsa site beklemede kalır, nedeni `theme_data_fill_error`'dadır; sağlık turu 30 dakikada bir yeniden dener, `fill --all --apply` hemen çalıştırır. Durdurulmuş siteye sağlık turu uğramaz: site açılınca dolar.

**`missing` siteler:** Plane'den çözülmez, iki yol var: temanın veri ZIP'ini site panelinde yüklemek (Site Ayarları → Yedekleme → içe aktar) ya da temayı Plane'den git deposuyla kurmak (depoda `sync.json` + `data/` varsa). Aynı sayfadaki dışa aktarma burada işe yaramaz: paket yokken `sync.json` bulamaz ve hata verir. ZIP içe aktarma veri senkronunu da başlatır; müşteri sitesinde bu ayrıca onay ister. Acil değildir: site bugün de paketsiz çalışıyor, eksik olan senkron ve pakete bağlı metinlerdir.

## İlk CMS deploy'undan önce: kopyası olmayan paketler

Son deploy'dan sonra ZIP ile yüklenmiş bir paket yalnız çalışan container'dadır ve ilk deploy'da silinir. Sunucuda önce bakılır (yalnız okur):

```bash
for c in $(docker ps --format '{{.Names}} {{.Image}}' | awk '/deamon-cms:/ {print $1}'); do
  docker exec "$c" sh -c 'for d in storage/app/theme-data/*/; do [ -d "$d" ] || continue; t=$(basename "$d");
    g=themes/.control-plane-git/$t; [ -e "$g/sync.json" ] || [ -d "$g/data" ] || [ -e "$g/theme/sync.json" ] || [ -d "$g/theme/data" ] || echo "'"$c"' $t git kopyasi yok"; done'
done
```

Listelenen site varsa paketi sakla ve volume takıldıktan sonra geri koy:

```bash
docker exec <container> tar -C /var/www/html/storage/app/theme-data -cf - <tema> > /root/theme-data-<site>.tar
docker exec -i -u www-data <yeni container> tar -C /var/www/html/storage/app/theme-data -xf - < /root/theme-data-<site>.tar
```

## Doğrulama

`status` satırında `attached`, `mounted=yes`, `package=installed` (ya da `theme`), `filled …`. `error` ve `!` satırı kalmamalı. Health 10 dakikada bir yenilenir; site sayfasındaki sağlık denetimi hemen yeniler.

## Geri alma

- **Deploy'dan önce:** Coolify → uygulama → Persistent Storage → `deamon-theme-data` satırını kaldır. Çalışan siteye etkisi yok.
- **Deploy'dan sonra:** genellikle bir şey gerekmez. Volume bir kez `www-data`'ya geçtiği için eski imaja dönmek de güvenlidir. Volume'suz düzene dönmek için satırı kaldırıp siteyi yeniden deploy et: paket eskisi gibi container katmanında kalır, sonraki deploy'da silinir.
- **Plane:** geri alınırsa (ya da `DEAMON_THEME_DATA_VOLUME` kapatılırsa) yeni siteler volume'suz kurulur, eklenmiş volume'lar Coolify'da durur. Üç sütun boş bırakılabilir.
