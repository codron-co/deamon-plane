<p>Need help with the Deamon connector for Claude? Email <a href="mailto:info@codron.co">info@codron.co</a>. We answer on weekdays between 09:00 and 18:00 (Türkiye time, UTC+3), usually within one business day. Please include your website address and, if something failed, the time and what you asked Claude.</p>

<h2>Connect your website</h2>
<h3>From the Claude connector directory</h3>
<ol>
    <li>In Claude, open Settings → Connectors → Browse connectors.</li>
    <li>Find Deamon and choose Connect.</li>
    <li>Enter your website address, for example <em>example.com</em>, and continue.</li>
    <li>Sign in to your own website's admin panel if asked, check the details and choose Allow.</li>
</ol>

<h3>As a custom connector</h3>
<p>Until Deamon appears in the directory, you can add it yourself in Claude (claude.ai or Claude Desktop):</p>
<ol>
    <li>Open Settings → Connectors → Add custom connector.</li>
    <li>Name: <strong>Deamon</strong>. URL: <code>https://mcp.codron.co/deamon/mcp</code>. Choose Add.</li>
    <li>Choose Connect, enter your website address and continue.</li>
    <li>Sign in to your own website's admin panel if asked, check the details and choose Allow.</li>
</ol>
<p>On Claude Team and Enterprise plans an Owner may need to add the connector for the organization first.</p>
<p>In Claude Code, run <code>claude mcp add --transport http deamon https://mcp.codron.co/deamon/mcp</code>, then type <code>/mcp</code> to sign in.</p>

<h2>Try it</h2>
<ul>
    <li>“Show my site info and usage limits”</li>
    <li>“List my pages and their SEO titles”</li>
    <li>“Draft a blog post but don't publish it”</li>
</ul>

<h2>Common questions</h2>
<p><strong>My website address is not accepted</strong> — the address must belong to a published website built on Deamon (version 2.0 or later). If you are sure it is, write to us.</p>
<p><strong>The connection limit is reached</strong> — each package allows a set number of connections. Revoke one you no longer use in Settings → MCP Connection, or ask us about a higher package.</p>
<p><strong>Undo a change</strong> — ask Claude to undo it, or open Settings → MCP Connection, select the action and choose undo.</p>
<p><strong>Disconnect</strong> — revoke the connection in your website's Settings → MCP Connection, or remove the Deamon connector in Claude under Settings → Connectors.</p>

<h2>More</h2>
<p><a href="{{ route('deamon-mcp.legal', ['page' => 'privacy', 'lang' => 'en', 'app' => 'claude']) }}">Privacy Policy</a> · <a href="{{ route('deamon-mcp.legal', ['page' => 'terms', 'lang' => 'en', 'app' => 'claude']) }}">Terms of Use</a> · <a href="https://deamon.codron.co">deamon.codron.co</a></p>
