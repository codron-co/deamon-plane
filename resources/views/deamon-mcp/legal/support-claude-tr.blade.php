<p>Claude için Deamon bağlayıcısıyla ilgili yardım için <a href="mailto:info@codron.co">info@codron.co</a> adresine yazın. Hafta içi 09:00–18:00 (Türkiye saati) arasında, genellikle bir iş günü içinde dönüyoruz. Lütfen sitenizin adresini ve bir sorun olduysa zamanını ve Claude'dan ne istediğinizi yazın.</p>

<h2>Sitenizi bağlayın</h2>
<h3>Claude bağlayıcı dizininden</h3>
<ol>
    <li>Claude'da Ayarlar → Bağlayıcılar → Bağlayıcılara göz at (Settings → Connectors → Browse connectors) sayfasını açın.</li>
    <li>Deamon'ı bulun ve Bağlan'ı (Connect) seçin.</li>
    <li>Sitenizin adresini yazın (ör. <em>ornek.com</em>) ve devam edin.</li>
    <li>İstenirse kendi sitenizin yönetim paneline giriş yapın, bilgileri kontrol edip izin verin (Allow).</li>
</ol>

<h3>Özel bağlayıcı olarak</h3>
<p>Deamon dizinde görünene kadar Claude'da (claude.ai ya da Claude Desktop) kendiniz ekleyebilirsiniz:</p>
<ol>
    <li>Ayarlar → Bağlayıcılar → Özel bağlayıcı ekle (Settings → Connectors → Add custom connector) sayfasını açın.</li>
    <li>Ad: <strong>Deamon</strong>. Adres: <code>https://mcp.codron.co/deamon/mcp</code>. Ekle'yi (Add) seçin.</li>
    <li>Bağlan'ı (Connect) seçin, sitenizin adresini yazıp devam edin.</li>
    <li>İstenirse kendi sitenizin yönetim paneline giriş yapın, bilgileri kontrol edip izin verin (Allow).</li>
</ol>
<p>Claude Team ve Enterprise planlarında bağlayıcıyı önce kuruluşun sahibinin (Owner) eklemesi gerekebilir.</p>
<p>Claude Code'da <code>claude mcp add --transport http deamon https://mcp.codron.co/deamon/mcp</code> komutunu çalıştırın, ardından giriş için <code>/mcp</code> yazın.</p>

<h2>Deneyin</h2>
<ul>
    <li>“Sitemin bilgilerini ve kullanım sınırlarını göster”</li>
    <li>“Sayfalarımı SEO başlıklarıyla listele”</li>
    <li>“Bir blog yazısı taslağı hazırla ama yayımlama”</li>
</ul>

<h2>Sık sorulanlar</h2>
<p><strong>Site adresim kabul edilmiyor</strong> — adres, Deamon ile kurulmuş (2.0 ya da üstü) ve yayında olan bir siteye ait olmalı. Eminseniz bize yazın.</p>
<p><strong>Bağlantı sınırı doldu</strong> — her paketin belli sayıda bağlantı hakkı vardır. Kullanmadığınız birini Ayarlar → MCP Bağlantısı sayfasından iptal edin ya da üst paket için bize yazın.</p>
<p><strong>Bir değişikliği geri almak</strong> — Claude'a geri almasını söyleyin ya da Ayarlar → MCP Bağlantısı sayfasında işlemi seçip geri alın.</p>
<p><strong>Bağlantıyı kesmek</strong> — sitenizin Ayarlar → MCP Bağlantısı sayfasından iptal edin ya da Deamon bağlayıcısını Claude'da Ayarlar → Bağlayıcılar sayfasından kaldırın.</p>

<h2>Diğer</h2>
<p><a href="{{ route('deamon-mcp.legal', ['page' => 'privacy', 'lang' => 'tr', 'app' => 'claude']) }}">Gizlilik Politikası</a> · <a href="{{ route('deamon-mcp.legal', ['page' => 'terms', 'lang' => 'tr', 'app' => 'claude']) }}">Kullanım Koşulları</a> · <a href="https://deamon.codron.co">deamon.codron.co</a></p>
