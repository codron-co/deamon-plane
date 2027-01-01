@extends('deamon-mcp.legal.layout')

@section('title', 'Support')

@section('content')
@if ($claude)
@include('deamon-mcp.legal.support-claude-en')
@else
<p>Need help with the Deamon plugin? Email <a href="mailto:info@codron.co">info@codron.co</a>. We answer on weekdays between 09:00 and 18:00 (Türkiye time, UTC+3), usually within one business day. Please include your website address and, if something failed, the time and what you asked the assistant.</p>

<h2>Connect your website</h2>
<ol>
    <li>In ChatGPT, add the Deamon plugin and choose to connect.</li>
    <li>Enter your website address, for example <em>example.com</em>, and continue.</li>
    <li>Sign in to your website's admin panel if asked, check the details and allow the connection.</li>
    <li>Back in ChatGPT, ask something like “Show my site info” or “List my pages”.</li>
</ol>

<h2>Common questions</h2>
<p><strong>“This address is not a Deamon site”</strong> — the address must belong to a website built on Deamon (version 2.0 or later). If you are sure it is, write to us.</p>
<p><strong>The connection limit is reached</strong> — each package allows a set number of connections. Revoke one you no longer use in Settings → MCP Connection, or ask us about a higher package.</p>
<p><strong>Undo a change</strong> — ask the assistant to undo it, or open Settings → MCP Connection, select the action and choose undo.</p>
<p><strong>Disconnect</strong> — revoke the connection in Settings → MCP Connection, or remove the plugin in ChatGPT.</p>

<h2>More</h2>
<p><a href="{{ route('deamon-mcp.legal', ['page' => 'privacy', 'lang' => 'en']) }}">Privacy Policy</a> · <a href="{{ route('deamon-mcp.legal', ['page' => 'terms', 'lang' => 'en']) }}">Terms of Use</a> · <a href="https://deamon.codron.co">deamon.codron.co</a></p>
@endif
@endsection
