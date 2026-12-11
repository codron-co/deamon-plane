<?php

return [
    'title' => 'Güvenilir ajan IP\'leri',
    'lede' => 'Bu adreslerden gelen istekler bütün Deamon sitelerinde yalnız Turnstile doğrulamasını atlar (ofis, Plane ve Coolify sunucuları). Liste imzalı agent ile sitelere aktarılır; env ve deploy gerekmez. Etiketler yalnız Plane\'de kalır.',
    'save' => 'Kaydet ve sitelere aktar',
    'push' => 'Sitelere yeniden aktar',
    'push_site' => 'Bu siteye yeniden aktar',
    'form_errors' => 'Listeyi düzeltip tekrar deneyin.',
    'list' => [
        'label' => 'Adresler',
        'hint' => 'Her satıra bir adres: IP ya da CIDR, ardından isteğe bağlı etiket (ör. 212.154.90.79 Ofis). Yalnız internette yönlendirilen adresler (özel, CGNAT, dokümantasyon ve Cloudflare aralıkları olmaz); IPv4 en geniş /24, IPv6 en geniş /48; en çok :max adres. Boş liste bütün sitelerde listeyi temizler.',
    ],
    'facts' => [
        'count' => 'Adres sayısı',
        'updated' => 'Son değişiklik',
        'updated_by' => 'Değiştiren',
        'last_pushed' => 'Son toplu aktarım',
    ],
    'not_set' => 'Henüz liste kaydedilmedi; sitelere bir şey gönderilmiyor.',
    'rollout' => [
        'title' => 'Sitelerdeki durum',
        'hint' => 'Canlı siteler sayılır. Kaydetmek listeyi sırayla bütün sitelere gönderir; alamayanlar saatlik denemede ve her deploy sonrasında yeniden denenir.',
        'counts' => ':in_sync güncel · :pending bekliyor · :failed hatalı · :cms_too_old eski CMS · :no_agent_secret agent anahtarı yok',
        'failed' => 'Son aktarımı kabul etmeyen siteler',
        'cms_too_old' => 'Eski CMS (deploy sonrası kendiliğinden alır)',
    ],
    'states' => [
        'in_sync' => 'Güncel',
        'pending' => 'Bekliyor',
        'failed' => 'Hatalı',
        'cms_too_old' => 'Eski CMS',
        'no_agent_secret' => 'Agent anahtarı yok',
        'not_set' => 'Liste yok',
    ],
    'site_line' => 'Güvenilir ajan IP\'leri',
    'errors' => [
        'invalid_entry' => ':line. satır: adres okunamadı.',
        'invalid_ip' => ':line. satır: ":ip" geçerli bir IP ya da CIDR değil.',
        'invalid_prefix' => ':line. satır: ":ip" önek uzunluğu geçersiz.',
        'too_broad' => ':line. satır: ":ip" çok geniş (IPv4 en geniş /:v4, IPv6 en geniş /:v6, IPv4 eşlemeli IPv6 en geniş /:mapped).',
        'not_public' => ':line. satır: ":ip" internette yönlendirilen bir adres değil (özel, loopback, link-local, CGNAT, dokümantasyon ve ayrılmış aralıklar kabul edilmez).',
        'cloudflare' => ':line. satır: ":ip" bir Cloudflare kenar adresi; gerçek istemci adresini yazın.',
        'label_too_long' => ':line. satır: etiket en çok :max karakter olur.',
        'too_many' => 'En çok :max adres girilebilir.',
        'not_set' => 'Önce listeyi kaydedin.',
    ],
    'flash' => [
        'saved' => 'Liste kaydedildi; :count siteye aktarım sıraya alındı.',
        'push_queued' => 'Liste bütün sitelere yeniden aktarılıyor.',
        'site_pushed' => ':site listeyi aldı.',
        'site_failed' => ':site listeyi almadı: :error',
    ],
];
