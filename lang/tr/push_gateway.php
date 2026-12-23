<?php

return [
    'title' => 'Mobil bildirim',
    'lede' => 'Sitelerin mobil uygulama bildirimleri Apple ve Google\'a buradan gider. Anahtarlar yalnız Plane\'de durur; siteler görmez.',
    'state_label' => 'Durum',
    'state' => [
        'running' => 'Çalışıyor',
        'paused' => 'Durduruldu',
    ],
    'state_hint' => [
        'running' => 'Bildirimi açık olan siteler gönderebilir.',
        'paused' => ':time tarihinden beri hiçbir site bildirim gönderemiyor.',
    ],
    'pause' => [
        'title' => 'Bütün bildirimler durdurulsun mu?',
        'confirm' => 'Yeniden başlatana kadar hiçbir site mobil bildirim gönderemez.',
        'stop' => 'Bütün bildirimleri durdur',
        'resume' => 'Yeniden başlat',
    ],
    'no_http2' => 'Sunucudaki PHP HTTP/2 desteklemiyor; Apple başka bağlantı kabul etmez.',
    'kinds' => [
        'apns' => 'Apple',
        'fcm' => 'Google',
    ],
    'platforms' => [
        'ios' => 'iPhone',
        'android' => 'Android',
    ],
    'environments' => [
        'all' => 'Canlı ve test',
        'production' => 'Canlı (App Store, TestFlight)',
        'sandbox' => 'Test (Xcode)',
    ],
    'statuses' => [
        'sent' => 'Gönderildi',
        'gone' => 'Telefon artık almıyor',
        'retry' => 'Sonra denenecek',
        'failed' => 'Gönderilemedi',
        'misconfigured' => 'Anahtar ya da kimlik hatası',
    ],
    'keys' => [
        'title' => 'Anahtarlar',
        'empty' => 'Kayıtlı anahtar yok.',
        'defined' => 'Tanımlı, …:last4',
        'uses' => '{0} kullanan uygulama yok|[1,*] :count uygulama kullanıyor',
        'replace' => 'Anahtarı değiştir',
        'replace_hint' => 'Yeni anahtar eskisinin yerine geçer; onu kullanan uygulamalar yeni anahtarla devam eder.',
        'delete' => 'Anahtarı sil',
        'delete_confirm' => '«:label» silinsin mi? Geri alınamaz.',
    ],
    'add' => [
        'apns' => 'Apple anahtarı ekle',
        'apns_hint' => 'Apple Developer > Keys bölümünden indirilen .p8 dosyası',
        'fcm' => 'Google anahtarı ekle',
        'fcm_hint' => 'Firebase > Proje ayarları > Hizmet hesapları bölümünden indirilen JSON dosyası',
        'secret_hint' => 'Şifreli saklanır ve bir daha gösterilmez.',
        'save' => 'Anahtarı kaydet',
    ],
    'fields' => [
        'label' => 'Ad',
        'key_id' => 'Anahtar kimliği (Key ID)',
        'team_id' => 'Ekip kimliği (Team ID)',
        'environment' => 'Ortam',
        'key_file' => '.p8 dosyası',
        'account_file' => 'Hizmet hesabı dosyası (JSON)',
    ],
    'errors' => [
        'key_file' => 'Dosya geçerli bir Apple bildirim anahtarı değil (.p8, P-256).',
        'account_file' => 'Dosya geçerli bir Google hizmet hesabı anahtarı değil.',
        'other_team' => 'Bu anahtarı kullanan uygulamalar başka bir Apple ekibine kayıtlı. Yeni anahtar ekleyip uygulamadan seçin.',
    ],
    'flash' => [
        'key_added' => 'Anahtar kaydedildi.',
        'key_replaced' => 'Anahtar değiştirildi.',
        'key_deleted' => 'Anahtar silindi.',
        'key_in_use' => 'Bu anahtarı kullanan uygulama var; önce uygulamadan kaldırın.',
        'paused' => 'Bütün bildirimler durduruldu.',
        'resumed' => 'Bildirimler yeniden başladı.',
    ],
    'summary' => [
        'title' => 'Son 7 gün',
        'empty' => 'Gönderim yok.',
        'counts' => ':sent gönderildi, :not_sent gönderilemedi',
    ],
];
