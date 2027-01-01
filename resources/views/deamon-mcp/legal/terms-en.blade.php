@extends('deamon-mcp.legal.layout')

@section('title', 'Terms of Use')

@section('content')
<p>These terms apply to the Deamon {{ $term }} for {{ $brand }} and other AI assistants and to the connection service at <strong>mcp.codron.co</strong> (together, “the service”), provided by Mehmet Emin İnci (CodRon), Kuruköprü Mah., Seyhan / Adana, Türkiye (“CodRon”, “we”). By connecting a website you accept these terms.</p>

<h2>Who can use it</h2>
<p>The service is for administrators of websites built on Deamon. You may connect only a website you are authorized to manage, with your own administrator account. Your agreement with CodRon for the website (package, add-ons and fees) continues to apply.</p>

<h2>What the service does</h2>
<p>The assistant can read and change your website's content and settings with the permissions of the account that approved the connection: pages, content blocks, menus, products, blog posts, media, translations, SEO and design settings. It cannot install or activate themes, change your password, or act on any other website.</p>

<h2>Your responsibilities</h2>
<ul>
    <li>Review what the assistant proposes before you confirm it. Changes are made on your instructions and you are responsible for the content published on your website.</li>
    <li>Do not use the service to publish unlawful content, infringe the rights of others, send spam, or try to access data you are not allowed to see.</li>
    <li>Keep your administrator account secure and revoke connections you no longer use.</li>
</ul>

<h2>Undo and history</h2>
<p>Every change made through the service is recorded on your website and can usually be undone from Settings → MCP Connection or by asking the assistant. Undo restores the previous version of the changed item; it cannot undo actions that were sent outside the website, and it is not a substitute for your own backups.</p>

<h2>Usage limits</h2>
<p>Each website has limits on connections, requests and image editing that depend on its Deamon package. A free tier is included; higher limits are available as paid add-ons in your Deamon agreement. The assistant tells you when a limit is reached.</p>

<h2>Availability</h2>
<p>We work to keep the service available and secure, but it is provided “as is”, without a guarantee that it will be uninterrupted or error-free. AI assistants can make mistakes; always check important changes. We may change, suspend or stop the service, and we will announce material changes in advance where we can.</p>

<h2>Liability</h2>
<p>To the extent permitted by law, CodRon is not liable for indirect or consequential damages, or for changes made on your instructions through the assistant. Nothing in these terms limits liability that cannot be limited by law.</p>

<h2>Third-party services</h2>
<p>{{ $brand }} and other assistants are provided by their own companies under their own terms. We are not responsible for their services.</p>

<h2>Governing law</h2>
<p>These terms are governed by the laws of the Republic of Türkiye. The courts and enforcement offices of Adana have jurisdiction, without prejudice to mandatory consumer rules.</p>

<h2>Contact</h2>
<p><a href="mailto:info@codron.co">info@codron.co</a></p>
@endsection
