@extends('deamon-mcp.legal.layout')

@section('title', 'Destek')

@section('content')
@if ($claude)
@include('deamon-mcp.legal.support-claude-tr')
@else
<p>Deamon eklentisiyle ilgili yardım için <a href="mailto:info@codron.co">info@codron.co</a> adresine yazın. Hafta içi 09:00–18:00 (Türkiye saati) arasında, genellikle bir iş günü içinde dönüyoruz. Lütfen sitenizin adresini ve bir sorun olduysa zamanını ve asistana ne istediğinizi yazın.</p>

<h2>Sitenizi bağlayın</h2>
<ol>
    <li>ChatGPT'de Deamon eklentisini ekleyin ve bağlanmayı seçin.</li>
    <li>Sitenizin adresini yazın (ör. <em>ornek.com</em>) ve devam edin.</li>
    <li>İstenirse sitenizin yönetim paneline giriş yapın, bilgileri kontrol edip izin verin.</li>
    <li>ChatGPT'ye dönüp “Sitemin bilgilerini göster” ya da “Sayfalarımı listele” gibi bir şey isteyin.</li>
</ol>

<h2>Sık sorulanlar</h2>
<p><strong>“Bu adres bir Deamon sitesi değil”</strong> — adres, Deamon ile kurulmuş (2.0 ya da üstü) bir siteye ait olmalı. Eminseniz bize yazın.</p>
<p><strong>Bağlantı sınırı doldu</strong> — her paketin belli sayıda bağlantı hakkı vardır. Kullanmadığınız birini Ayarlar → MCP Bağlantısı sayfasından iptal edin ya da üst paket için bize yazın.</p>
<p><strong>Bir değişikliği geri almak</strong> — asistana geri almasını söyleyin ya da Ayarlar → MCP Bağlantısı sayfasında işlemi seçip geri alın.</p>
<p><strong>Bağlantıyı kesmek</strong> — Ayarlar → MCP Bağlantısı sayfasından iptal edin ya da eklentiyi ChatGPT'den kaldırın.</p>

<h2>Diğer</h2>
<p><a href="{{ route('deamon-mcp.legal', ['page' => 'privacy', 'lang' => 'tr']) }}">Gizlilik Politikası</a> · <a href="{{ route('deamon-mcp.legal', ['page' => 'terms', 'lang' => 'tr']) }}">Kullanım Koşulları</a> · <a href="https://deamon.codron.co">deamon.codron.co</a></p>
@endif
@endsection
