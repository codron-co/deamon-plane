<?php

return [
    'title' => 'Yazılım e-postası',
    'lede' => 'Deamon yazılım mailleri (şifre sıfırlama, yeni sipariş/üye, haftalık rapor, site durumu). Hostinger posta kutularından ayrıdır. Ayarlar tüm sitelere HMAC ile aktarılır; site başına bildirim override’ı site detayındadır.',
    'save' => 'Kaydet',
    'push' => 'Sitelere yeniden aktar',
    'form_errors' => 'İşaretli alanları düzeltip tekrar deneyin.',
    'state_label' => 'Durum',
    'state_pushed_at' => 'Son aktarım: :time',
    'state' => [
        'unconfigured' => 'Yapılandırılmadı',
        'push_failed' => 'Son gönderim başarısız · :count site',
        'not_pushed' => 'Etkin · sitelere aktarılmadı',
        'active' => 'Etkin',
    ],
    'state_hint' => [
        'unconfigured' => 'Yazılım maili kapalı veya SMTP alanları eksik. Sitelerden şifre sıfırlama ve bildirim maili çıkmaz.',
        'push_failed' => ':count sitenin agent’ı son ayar gönderimini kabul etmedi. Bu sitelerde yazılım maili hâlâ eski ayarla çalışıyor. Siteler: :sites',
        'not_pushed' => 'Ayarlar kayıtlı ama henüz hiçbir siteye aktarılmadı. “Sitelere yeniden aktar” ile gönderin.',
        'active' => 'SMTP hazır ve son gönderimi tüm siteler kabul etti.',
    ],
    'smtp' => [
        'title' => 'SMTP',
        'hint' => 'CMS admin yazılım mailleri ve Plane ops bildirimleri bu SMTP üzerinden gider. Site üye/iletişim mailleri site mail modülünde kalır.',
    ],
    'notifications' => [
        'title' => 'Bildirimler',
        'hint' => 'Global varsayılanlar. Site detayında override edebilirsiniz. cms = site CMS gönderir; plane = Plane gönderir.',
        'columns' => [
            'type' => 'Tür',
            'scope' => 'Kapsam',
            'enabled' => 'Açık',
            'options' => 'Seçenekler',
        ],
    ],
    'types' => [
        'password_reset' => [
            'label' => 'Yönetici şifre sıfırlama',
            'description' => 'CMS yöneticisinin “şifremi unuttum” bağlantısı.',
        ],
        'admin_welcome' => [
            'label' => 'Yeni yönetici hesabı',
            'description' => 'Panel yöneticisi açılınca giden karşılama e-postası.',
        ],
        'weekly_visitor_report' => [
            'label' => 'Haftalık ziyaretçi raporu',
            'description' => 'Varsayılan gün pazartesi 08:00 (Europe/Istanbul); site başına değiştirilebilir.',
        ],
        'member_new' => [
            'label' => 'Yeni üye',
            'description' => 'Mağazadan üye olununca site yöneticisine gider.',
        ],
        'order_new' => [
            'label' => 'Yeni sipariş',
            'description' => 'Yeni sipariş site yöneticisine gider; müşterinin sipariş e-postası site mail modülünde kalır.',
        ],
        'site_published' => [
            'label' => 'Site yayına alındı',
            'description' => 'CMS’te yayın durumu Yayında yapılınca.',
        ],
        'site_unpublished' => [
            'label' => 'Site yayından kaldırıldı',
            'description' => 'CMS’te yayın durumu Taslak yapılınca.',
        ],
        'site_down' => [
            'label' => 'Site kapalı ya da sağlıksız',
            'description' => 'Agent sağlık kontrolü başarısız oldu.',
        ],
        'site_up' => [
            'label' => 'Site düzeldi',
            'description' => 'Başarısız kontrolden sonra sağlık yeniden geçti.',
        ],
        'site_version_update' => [
            'label' => 'Deamon sürümü değişti',
            'description' => 'Sağlık yanıtındaki sürüm, seçilen eşikte değişince.',
        ],
        'deploy_failed' => [
            'label' => 'Deploy başarısız',
            'description' => 'Coolify deploy’u hata verdi.',
        ],
        'package_request_new' => [
            'label' => 'Yeni paket talebi',
            'description' => 'Bir site paket ya da ek paket istedi.',
        ],
        'package_request_receipt' => [
            'label' => 'Paket dekontu geldi',
            'description' => 'Bir site paket talebinin banka dekontunu gönderdi.',
        ],
        'comail_welcome' => [
            'label' => 'CoMail karşılama e-postası',
            'description' => 'Her yeni CoMail kutusuna kurulum rehberi (webmail, iPhone, Android, Outlook). H-Posta taşımalarında gitmez.',
        ],
        'site_order_attention' => [
            'label' => 'Site siparişi ilgi bekliyor',
            'description' => 'Sipariş bir adımda durdu, askıya alınamadı ya da yeniden açılamadı ya da verisi silinmeyi bekliyor. Yalnız operatörlere gider.',
        ],
        'site_assistant_attention' => [
            'label' => 'Site asistanı durdu',
            'description' => 'Aylık harcama sınırına ulaşıldı (ayda bir) ya da model hesabı çağrıları reddediyor (günde bir). Yalnız operatörlere gider.',
        ],
        'comail_rate_limited' => [
            'label' => 'CoMail gönderim sınırına ulaşıldı',
            'description' => 'Bir alan adı saatlik gönderim sınırına takıldı; alan adı başına günde en çok bir e-posta, yalnız operatörlere.',
        ],
    ],
    'fields' => [
        'enabled' => 'Yazılım e-postasını etkinleştir',
        'host' => 'SMTP host',
        'port' => 'Port',
        'encryption' => 'Şifreleme',
        'username' => 'Kullanıcı',
        'password' => 'Şifre',
        'password_hint' => 'SMTP şifresini yapıştırın.',
        'password_saved' => 'Şifre kayıtlı. Değiştirmek istemiyorsanız boş bırakın.',
        'from_address' => 'Gönderen adres',
        'from_name' => 'Gönderen adı',
        'default_admin_recipient' => 'Varsayılan alıcı',
        'default_admin_recipient_hint' => 'Site override yoksa yazılım bildirimleri buraya gider. Plane ops kullanıcıları da site down/up maillerine eklenir.',
        'day' => 'Haftanın günü (0=Pazar … 1=Pazartesi)',
        'hour' => 'Saat (0–23, Europe/Istanbul)',
        'site_recipient' => 'Site yazılım e-posta alıcısı',
        'site_override' => 'Bildirim override (boş = global)',
        'weekday' => 'Haftanın günü',
        'send_hour' => 'Gönderim saati (Europe/Istanbul)',
        'version_threshold' => 'Bildirim eşiği',
    ],
    'weekdays' => [
        0 => 'Pazar',
        1 => 'Pazartesi',
        2 => 'Salı',
        3 => 'Çarşamba',
        4 => 'Perşembe',
        5 => 'Cuma',
        6 => 'Cumartesi',
    ],
    'version_thresholds' => [
        'patch' => 'Her sürümde (yama dahil)',
        'minor' => 'Minor ve üstü',
        'major' => 'Yalnız major',
    ],
    'errors' => [
        'password_required_for_new_host' => 'SMTP sunucusu veya portu değişti. Parolayı yeniden girin; kayıtlı parola yalnız kayıtlı sunucuya gönderilir.',
    ],
    'flash' => [
        'saved' => 'Yazılım e-posta ayarları kaydedildi.',
        'saved_push_queued' => 'Yazılım e-posta ayarları kaydedildi. Sitelere aktarım kuyruğa alındı.',
        'pushed' => 'Yazılım e-posta ayarları :count siteye yeniden aktarıldı.',
        'pushed_queued' => 'Sitelere yeniden aktarım kuyruğa alındı.',
        'site_saved' => 'Site yazılım e-posta override kaydedildi.',
        'site_push_queued' => 'Siteye aktarım arka planda yapılıyor; sonucu Yazılım maili sayfasındaki durum gösterir.',
    ],
    'test' => [
        'button' => 'Test e-postası gönder',
        'to' => 'Test alıcısı',
        'to_hint' => 'Varsayılan olarak yukarıdaki varsayılan alıcı kullanılır.',
        'subject' => 'Deamon yazılım e-postası testi',
        'body' => 'Bu iletiyi aldıysanız Plane SMTP ayarları çalışıyor demektir.',
        'sent' => 'Test e-postası :email adresine gönderildi.',
        'failed' => 'Test e-postası gönderilemedi. SMTP ayarlarını kontrol edin.',
        'not_ready' => 'Önce yazılım e-postasını etkinleştirin; host, kullanıcı, şifre ve gönderen adresini doldurun.',
        'no_recipient' => 'Test alıcısı girin veya yukarıda varsayılan alıcıyı ayarlayın.',
    ],
    'unsubscribe' => [
        'title' => 'E-posta tercihi güncellendi',
        'done' => 'Artık bu tür Plane operasyon bildirimlerini almayacaksınız.',
        'footer' => 'Bu operasyon bildirimini bir Plane kullanıcısı olduğunuz için alıyorsunuz.',
        'link' => 'Bu bildirim türünden ayrıl',
    ],
];
