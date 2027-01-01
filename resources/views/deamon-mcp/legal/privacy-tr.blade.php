@extends('deamon-mcp.legal.layout')

@section('title', 'Gizlilik Politikası')

@section('content')
<p>Bu politika, Deamon ile kurulmuş bir web sitesini Deamon {{ $claude ? 'bağlayıcısı' : 'eklentisi' }} ve <strong>mcp.codron.co</strong> bağlantı hizmeti üzerinden {{ $claude ? "Claude'a" : "ChatGPT'ye" }} (ya da Model Context Protocol destekleyen başka bir yapay zekâ asistanına) bağladığınızda hangi verilerin işlendiğini açıklar.</p>

<h2>Biz kimiz</h2>
<p>Hizmeti Mehmet Emin İnci (CodRon), Kuruköprü Mah., Seyhan / Adana, Türkiye (“CodRon”, “biz”) işletir. CodRon, Deamon web sitesi altyapısını geliştirir ve barındırır. İletişim: <a href="mailto:info@codron.co">info@codron.co</a>.</p>

<h2>{{ $claude ? 'Bağlayıcı' : 'Eklenti' }} ne yapar</h2>
<p>{{ $claude ? 'Bağlayıcı' : 'Eklenti' }}, bir Deamon sitesinin yöneticisinin o siteyi sohbetle okumasını ve değiştirmesini sağlar: sayfalar, içerik blokları, menüler, ürünler, blog yazıları, medya, çeviriler, SEO ve tasarım ayarları. Asistan yalnız bağlantıyı onaylayan yöneticinin yetkileriyle ve yalnız o sitede çalışır.</p>

<h2>İşlenen veriler</h2>
<ul>
    <li><strong>Bağlantı kayıtları</strong> (mcp.codron.co'da): bağladığınız sitenin adresi, kayıt olan uygulamanın adı ve dönüş adresi (ör. {{ $brand }}), kaydı yapan cihazın kısaltılmış ağ adresi (IPv4'te /24, IPv6'da /64), bağlantının açıldığı ve son kullanıldığı zaman, durumu ve sitenizin verdiği erişim anahtarları. Sitenin anahtarları şifreli, bizim anahtarlarımız yalnız tek yönlü özet olarak saklanır.</li>
    <li><strong>İstekler</strong>: asistanın her isteği sitenize iletilir, cevap geri gönderilir. Bağlantı hizmeti istek ve cevapların içeriğini saklamaz ve günlüğe yazmaz. IP adresiniz yalnız istek sınırlarını uygulamak için kısa süre kullanılır.</li>
    <li><strong>İşlem geçmişi</strong> (kendi sitenizde): Deamon siteniz {{ $claude ? 'bağlayıcıyla' : 'eklentiyle' }} yapılan her işlemi (işlemin adı, girdisi, kısa sonuç, zaman ve IP adresi) kaydeder ve değişikliğin geri alınabilmesi için içeriğin önceki hâlini tutar. Bu geçmişi yönetim panelinizde Ayarlar → MCP Bağlantısı sayfasında görürsünüz.</li>
    <li><strong>Giriş</strong>: girişi mcp.codron.co'da değil, kendi sitenizde yaparsınız. Şifrenizi hiçbir zaman görmeyiz.</li>
</ul>

<h2>Yapmadıklarımız</h2>
<ul>
@if ($claude)
    <li>Claude sohbetlerinizi okumayız; yalnız asistanın gönderdiği araç çağrılarını alırız.</li>
@else
    <li>ChatGPT sohbetlerinizi okumayız; yalnız asistanın sitenize gönderdiği işlemleri alırız.</li>
@endif
    <li>Verileri satmayız, reklam için kullanmayız, yapay zekâ modeli eğitmek için kullanmayız.</li>
    <li>Onayladığınız site ve yetkiler dışında hiçbir şeye erişmeyiz.</li>
</ul>

@if ($claude)
<h2>Anthropic ve diğer asistan sağlayıcıları</h2>
<p>Claude'a yazdıklarınızı ve bağlayıcının Claude'a döndürdüğü sonuçları Anthropic, <a href="https://www.anthropic.com/legal/privacy" rel="noopener">Anthropic gizlilik politikası</a> kapsamında işler. Başka bir asistan kullanıyorsanız onun sağlayıcısının politikası geçerlidir.</p>
@else
<h2>OpenAI ve diğer asistan sağlayıcıları</h2>
<p>ChatGPT'ye yazdıklarınızı ve eklentinin ChatGPT'ye döndürdüğü sonuçları OpenAI, <a href="https://openai.com/policies/privacy-policy/" rel="noopener">OpenAI gizlilik politikası</a> kapsamında işler. Başka bir asistan kullanıyorsanız onun sağlayıcısının politikası geçerlidir.</p>
@endif

<h2>Saklama süreleri</h2>
<ul>
    <li>Hiç kullanılmayan kayıtlar bir saat, tamamlanmamış giriş istekleri bir gün sonra silinir.</li>
    <li>Erişim anahtarları bir saatte, yenileme anahtarları 30 günde geçersiz olur. Bağlantı kayıtları bağlantı sürdükçe ve iptalden sonra güvenlik denetim izi için tutulur.</li>
    <li>Sitenizdeki işlem geçmişi site verinizin parçasıdır; siz ya da talebiniz üzerine biz silene veya site hesabı kapanana kadar tutulur.</li>
</ul>

<h2>Güvenlik</h2>
<p>Bütün trafik HTTPS ile taşınır. Giriş, PKCE ile OAuth 2.1 kullanır. Anahtarlar şifreli ya da özet olarak saklanır, her bağlantının istek sınırı vardır ve bağlantıyı istediğiniz an iptal edebilirsiniz.</p>

<h2>Seçimleriniz ve haklarınız</h2>
<ul>
    <li>Bağlantıyı istediğiniz an Deamon yönetim panelinizden (Ayarlar → MCP Bağlantısı) ya da {{ $claude ? "bağlayıcıyı Claude'dan" : "eklentiyi ChatGPT'den" }} kaldırarak kesebilirsiniz.</li>
    <li>6698 sayılı Kişisel Verilerin Korunması Kanunu (KVKK) ve uygulandığı durumlarda AB GDPR kapsamında kişisel verilerinize erişme, düzeltme, silme ve işlenmesine itiraz etme haklarınız vardır. Başvuru: <a href="mailto:info@codron.co">info@codron.co</a>.</li>
    <li>Hizmet site yöneticileri içindir; 13 yaşından küçüklere yönelik değildir.</li>
</ul>

<h2>Değişiklikler</h2>
<p>Hizmet değiştiğinde bu sayfayı güncelleriz; en son sürümün tarihi üstte yazar. Genel gizlilik politikamız: <a href="https://codron.co/gizlilik-politikasi">codron.co/gizlilik-politikasi</a>.</p>
@endsection
