@extends('deamon-mcp.legal.layout')

@section('title', 'Kullanım Koşulları')

@section('content')
<p>Bu koşullar, {{ $brand }} ve diğer yapay zekâ asistanları için Deamon {{ $claude ? 'bağlayıcısına' : 'eklentisine' }} ve <strong>mcp.codron.co</strong> bağlantı hizmetine (birlikte “hizmet”) uygulanır. Hizmeti Mehmet Emin İnci (CodRon), Kuruköprü Mah., Seyhan / Adana, Türkiye (“CodRon”, “biz”) sunar. Bir site bağladığınızda bu koşulları kabul etmiş olursunuz.</p>

<h2>Kimler kullanabilir</h2>
<p>Hizmet, Deamon ile kurulmuş sitelerin yöneticileri içindir. Yalnız yönetmeye yetkili olduğunuz bir siteyi, kendi yönetici hesabınızla bağlayabilirsiniz. Site için CodRon ile yaptığınız sözleşme (paket, ek paketler ve ücretler) geçerliliğini korur.</p>

<h2>Hizmet ne yapar</h2>
<p>Asistan, bağlantıyı onaylayan hesabın yetkileriyle sitenizin içeriğini ve ayarlarını okuyabilir ve değiştirebilir: sayfalar, içerik blokları, menüler, ürünler, blog yazıları, medya, çeviriler, SEO ve tasarım ayarları. Tema kuramaz ya da etkinleştiremez, şifrenizi değiştiremez, başka bir sitede işlem yapamaz.</p>

<h2>Sorumluluklarınız</h2>
<ul>
    <li>Asistanın önerdiğini onaylamadan önce gözden geçirin. Değişiklikler sizin talimatınızla yapılır; sitenizde yayımlanan içerikten siz sorumlusunuz.</li>
    <li>Hizmeti hukuka aykırı içerik yayımlamak, başkalarının haklarını ihlal etmek, istenmeyen ileti göndermek ya da görme yetkiniz olmayan verilere erişmeye çalışmak için kullanmayın.</li>
    <li>Yönetici hesabınızı güvende tutun ve kullanmadığınız bağlantıları iptal edin.</li>
</ul>

<h2>Geri alma ve geçmiş</h2>
<p>Hizmetle yapılan her değişiklik sitenizde kaydedilir ve çoğunlukla Ayarlar → MCP Bağlantısı sayfasından ya da asistana söyleyerek geri alınabilir. Geri alma, değişen öğenin önceki hâlini getirir; site dışına gönderilmiş işlemleri geri alamaz ve kendi yedeklerinizin yerini tutmaz.</p>

<h2>Kullanım sınırları</h2>
<p>Her sitenin bağlantı, istek ve görsel düzenleme sınırları Deamon paketine göre belirlenir. Ücretsiz bir kullanım düzeyi vardır; daha yüksek sınırlar Deamon sözleşmenize ücretli ek paket olarak eklenir. Sınır dolduğunda asistan bunu size söyler.</p>

<h2>Erişilebilirlik</h2>
<p>Hizmeti erişilebilir ve güvenli tutmak için çalışırız; ancak hizmet “olduğu gibi” sunulur, kesintisiz ya da hatasız olacağı garanti edilmez. Yapay zekâ asistanları hata yapabilir; önemli değişiklikleri her zaman kontrol edin. Hizmeti değiştirebilir, askıya alabilir ya da sonlandırabiliriz; önemli değişiklikleri mümkün olduğunda önceden duyururuz.</p>

<h2>Sorumluluğun sınırı</h2>
<p>Yasanın izin verdiği ölçüde CodRon, dolaylı zararlardan ve asistan aracılığıyla sizin talimatınızla yapılan değişikliklerden sorumlu değildir. Bu koşullar, yasaya göre sınırlanamayan sorumluluğu sınırlamaz.</p>

<h2>Üçüncü taraf hizmetler</h2>
<p>{{ $brand }} ve diğer asistanlar kendi şirketlerince, kendi koşullarıyla sunulur. Onların hizmetlerinden sorumlu değiliz.</p>

<h2>Uygulanacak hukuk</h2>
<p>Bu koşullar Türkiye Cumhuriyeti hukukuna tabidir. Tüketici mevzuatının emredici hükümleri saklı kalmak kaydıyla Adana mahkemeleri ve icra daireleri yetkilidir.</p>

<h2>İletişim</h2>
<p><a href="mailto:info@codron.co">info@codron.co</a></p>
@endsection
