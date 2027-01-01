@extends('deamon-mcp.legal.layout')

@section('title', 'Privacy Policy')

@section('content')
<p>This policy explains what data is processed when you connect a website built on Deamon to {{ $brand }} (or another AI assistant that supports the Model Context Protocol) through the Deamon {{ $term }} and its connection service at <strong>mcp.codron.co</strong>.</p>

<h2>Who we are</h2>
<p>The service is operated by Mehmet Emin İnci (CodRon), Kuruköprü Mah., Seyhan / Adana, Türkiye (“CodRon”, “we”). CodRon develops and hosts the Deamon website platform. Contact: <a href="mailto:info@codron.co">info@codron.co</a>.</p>

<h2>What the {{ $term }} does</h2>
<p>The {{ $term }} lets an administrator of a Deamon website read and change that website from a chat: pages, content blocks, menus, products, blog posts, media, translations, SEO and design settings. The assistant works only with the permissions of the administrator who approved the connection, on that one website.</p>

<h2>Data we process</h2>
<ul>
    <li><strong>Connection records</strong> (on mcp.codron.co): the address of the website you connect, the name and return address of the app that registered (for example {{ $brand }}), a shortened network address of the registering device (/24 for IPv4, /64 for IPv6), when the connection was created and last used, its status, and the access tokens your website issued. Website tokens are stored encrypted; our own tokens are stored only as one-way hashes.</li>
    <li><strong>Requests</strong>: each request from the assistant is forwarded to your website and the answer is sent back. The connection service does not store or log the content of requests or answers. Your IP address is used briefly to apply rate limits.</li>
    <li><strong>Action history</strong> (on your own website): your Deamon website records every action taken through the {{ $term }} (the action name, its input, a short result, the time and the IP address) and keeps the previous version of changed content so that the change can be undone. You can see this history in your admin panel under Settings → MCP Connection.</li>
    <li><strong>Sign-in</strong>: you sign in on your own website, never on mcp.codron.co. We never see your password.</li>
</ul>

<h2>What we do not do</h2>
<ul>
@if ($claude)
    <li>We do not read your Claude conversations. We only receive the tool calls the assistant sends.</li>
@else
    <li>We do not read your ChatGPT conversations. We only receive the actions the assistant sends to your website.</li>
@endif
    <li>We do not sell data, use it for advertising, or use it to train AI models.</li>
    <li>We do not access anything beyond the website and the permissions you approved.</li>
</ul>

@if ($claude)
<h2>Anthropic and other assistant providers</h2>
<p>What you type in Claude and the results the connector returns to Claude are processed by Anthropic under <a href="https://www.anthropic.com/legal/privacy" rel="noopener">Anthropic's privacy policy</a>. If you use another assistant, its provider's policy applies.</p>
@else
<h2>OpenAI and other assistant providers</h2>
<p>What you type in ChatGPT and the results the plugin returns to ChatGPT are processed by OpenAI under <a href="https://openai.com/policies/privacy-policy/" rel="noopener">OpenAI's privacy policy</a>. If you use another assistant, its provider's policy applies.</p>
@endif

<h2>Retention</h2>
<ul>
    <li>Registrations that are never used are deleted after one hour; unfinished sign-in requests after one day.</li>
    <li>Access tokens expire after one hour, refresh tokens after 30 days. Connection records are kept while the connection exists and for the security audit trail after it is revoked.</li>
    <li>Action history on your website is part of your website data and is kept until you or we delete it at your request, or until the website account is closed.</li>
</ul>

<h2>Security</h2>
<p>All traffic uses HTTPS. Sign-in uses OAuth 2.1 with PKCE. Tokens are encrypted or hashed at rest, every connection has request limits, and you can revoke a connection at any time.</p>

<h2>Your choices and rights</h2>
<ul>
    <li>Disconnect at any time in your Deamon admin panel (Settings → MCP Connection) or by removing the {{ $term }} in {{ $brand }}.</li>
    <li>Under the Turkish Personal Data Protection Law No. 6698 (KVKK) and, where it applies, the EU GDPR, you can ask to access, correct or delete your personal data, or object to its processing. Write to <a href="mailto:info@codron.co">info@codron.co</a>.</li>
    <li>The service is meant for website administrators and is not directed at children under 13.</li>
</ul>

<h2>Changes</h2>
<p>We will update this page when the service changes. The date at the top shows the latest version. Our general privacy policy is at <a href="https://codron.co/gizlilik-politikasi">codron.co/gizlilik-politikasi</a>.</p>
@endsection
