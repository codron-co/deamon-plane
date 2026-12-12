<?php

return [
    'title' => 'Bot Koruması',
    'scope' => 'site trafiği',
    'lede' => 'Siteyi tarayan botları web sunucusunda sayar ya da durdurur. Formların Turnstile doğrulamasından ayrıdır. Buradan seçilen kip, site sahibinin ayarının önüne geçer.',
    'loading' => 'Siteden okunuyor…',
    'load_failed' => 'Bot Koruması okunamadı.',
    'retry' => 'Yeniden dene',
    'refresh' => 'Yeniden oku',
    'working' => 'Uygulanıyor…',
    'modes' => [
        'off' => 'Kapalı',
        'observe' => 'Yalnız izle',
        'enforce' => 'Açık',
        'auto' => 'Site ayarı',
    ],
    'facts' => [
        'stopped' => 'Son 24 saatte durdurulan',
        'would_stop' => 'Son 24 saatte, açık olsaydı durdurulacak',
        'mode' => 'Plane kipi',
    ],
    'apply_error' => 'Site ayarı web sunucusuna uygulayamadı: :error',
    'confirm' => [
        'title' => 'Bot Koruması kipi',
        'label' => 'Uygula',
        'off' => ':name sitesinde koruma kapatılsın mı? Botlar durdurulmaz ve sayılmaz.',
        'observe' => ':name sitesinde yalnız izlensin mi? Botlar sayılır, durdurulmaz.',
        'enforce' => ':name sitesinde koruma açılsın mı? Bot sayılan istekler siteye ulaşmaz.',
        'auto' => ':name sitesi kendi ayarına dönsün mü? Plane seçimi kaldırılır.',
    ],
    'flash' => [
        'saved' => 'Bot Koruması: :mode. Site bir dakika içinde uygular.',
        'fleet_queued' => 'Bot Koruması :count sitede «:mode» yapılıyor; işler kuyrukta.',
    ],
    'errors' => [
        'cms_too_old' => 'Bu sitenin sürümünde Bot Koruması yok.',
        'no_agent_secret' => 'Sitede Plane bağlantı anahtarı yok.',
        'no_base_url' => 'Sitenin adresi tanımlı değil.',
        'timeout' => 'Site zamanında cevap vermedi.',
        'http_error' => 'Siteye bağlanılamadı.',
        'invalid_response' => 'Site beklenmeyen bir cevap verdi.',
        'not_applied' => 'Site isteği aldı ama seçilen kipi kaydetmedi.',
        'push_in_progress' => 'Bu sitede başka bir kip değişikliği sürüyor; birazdan yeniden deneyin.',
        'request_failed' => 'Kip değiştirilemedi.',
        'confirm_fleet' => 'Bu işlem bütün canlı siteleri etkiler: `confirmed: true` gerekir.',
        'other' => 'Site cevabı: :error',
    ],
];
