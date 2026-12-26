<?php

return [
    'title' => 'Site asistanı',
    'lede' => 'Müşterinin Site İstekleri\'ne yazdığı isteği hazırlar. Yalnız taslak yazar; yayına müşteri alır. Her istek için 15 dakikalık, yalnız o isteğe geçen bir anahtar kullanır.',
    'toggle' => ':name için site asistanı',
    'states' => [
        'off' => 'Kapalı',
        'on' => 'Açık',
        'opening' => 'Siteye gönderiliyor',
        'closing' => 'Kapatılıyor',
        'failed' => 'Siteye ulaşmadı',
        'stopped' => 'Durduruldu',
        'unsupported' => 'Desteklenmiyor',
        'module_off' => 'Modül kapalı',
        'no_agent' => 'Bağlantı yok',
    ],
    'hints' => [
        'off' => 'Müşteri istek yazabilir, asistan bakmaz.',
        'on' => 'İstekleri asistan hazırlar, müşteri yayına alır.',
        'opening' => 'Site onaylayınca çalışmaya başlar.',
        'closing' => 'Yeni istek almıyor. Site onaylamasa da eldeki anahtar en geç 15 dakikada ölür.',
        'failed' => 'Asistan bu sitede çalışmıyor; yeniden denenecek.',
        'stopped' => 'Sistem ekranından bütün sitelerde durduruldu.',
        'unsupported' => 'Sitenin CMS sürümü asistanı desteklemiyor. Site güncellenince açılabilir.',
        'module_off' => 'Önce sitede Site İstekleri modülünü açın.',
        'no_agent' => 'Plane bu siteye bağlı değil.',
    ],
    'confirm' => [
        'enable' => 'Site İstekleri\'ne yazılanları bundan sonra asistan hazırlar. Yayına yine müşteri alır.',
        'enable_label' => 'Aç',
        'stop_title' => 'Bütün sitelerde durdur',
        'stop' => 'Asistan hiçbir siteden istek almaz, eldeki anahtarlar geçersiz olur. Yarım kalan taslaklar silinmez. Sitelerin açık/kapalı seçimi korunur.',
        'resume_title' => 'Yeniden çalıştır',
        'resume' => 'Asistan, açık olduğu sitelerde yeniden çalışmaya başlar.',
    ],
    'actions' => [
        'stop' => 'Hepsini durdur',
        'resume' => 'Yeniden çalıştır',
    ],
    'fleet' => [
        'running' => 'Çalışıyor',
        'stopped' => 'Durduruldu',
        'kept' => '{0} Hiçbir site seçili değil|[1,*] Yeniden çalışınca :count sitede devam eder',
        'sites' => '{0} Hiçbir sitede açık değil|[1,*] :count sitede açık',
    ],
    'flash' => [
        'enabled' => 'Site asistanı açıldı: :name.',
        'disabled' => 'Site asistanı kapatıldı: :name.',
        'failed' => 'Seçim kaydedildi ama siteye ulaşılamadı. Asistan henüz çalışmıyor; yeniden denenecek.',
        'stopped' => '{0} Asistan durduruldu. Açık olduğu site yoktu.|[1,*] Asistan durduruldu. :count siteye haber veriliyor.',
        'resumed' => '{0} Asistan yeniden çalışıyor. Henüz hiçbir sitede açık değil.|[1,*] Asistan yeniden çalışıyor. :count siteye haber veriliyor.',
    ],
];
