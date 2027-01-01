<?php

namespace Tests\Feature\DeamonMcpGateway;

use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpSetting;
use App\Services\DeamonMcp\DeamonMcpGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class GatewayProxyTest extends DeamonMcpGatewayTestCase
{
    public function test_no_or_bad_token_answers_401_with_resource_metadata(): void
    {
        $expected = 'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/deamon/mcp"';

        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            ->assertUnauthorized()->assertHeader('WWW-Authenticate', $expected);
        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['Authorization' => 'Bearer dgw_nope'])
            ->assertUnauthorized()->assertHeader('WWW-Authenticate', $expected.', error="invalid_token"');
        // The bare product path is an alias of the endpoint.
        $this->postJson('/deamon', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_get_and_delete_are_405(): void
    {
        $this->get('/deamon/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->delete('/deamon/mcp')->assertStatus(405);
    }

    public function test_session_header_and_status_pass_through(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->mcpAnswers[] = ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['protocolVersion' => '2025-06-18']], 'headers' => ['Mcp-Session-Id' => 'sess-1']];
        $this->rpc($access, 'initialize', ['Mcp-Session-Id' => 'client-sess', 'MCP-Protocol-Version' => '2025-06-18'])
            ->assertOk()
            ->assertHeader('Mcp-Session-Id', 'sess-1')
            ->assertJsonPath('result.protocolVersion', '2025-06-18');

        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin'
            && $r->hasHeader('Mcp-Session-Id', 'client-sess')
            && $r->hasHeader('Mcp-Protocol-Version', '2025-06-18')
            && str_contains($r->header('Accept')[0] ?? '', 'text/event-stream'));

        $this->mcpAnswers[] = ['status' => 202, 'body' => ''];
        $this->rpc($access, 'notifications/initialized')->assertStatus(202);

        $this->mcpAnswers[] = ['status' => 429, 'body' => ['jsonrpc' => '2.0', 'id' => 7, 'error' => ['code' => -32000, 'message' => 'Günlük sınır doldu']], 'headers' => ['Retry-After' => '60']];
        $this->rpc($access, 'tools/call')->assertStatus(429)->assertHeader('Retry-After', '60')->assertJsonPath('error.message', 'Günlük sınır doldu');
    }

    public function test_method_and_name_headers_of_newer_clients_reach_the_site(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->mcpAnswers[] = ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['content' => []]]];
        $this->rpc($access, 'tools/call', ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'get_site_info'])
            ->assertOk();

        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin'
            && $r->hasHeader('Mcp-Protocol-Version', '2026-07-28')
            && $r->hasHeader('Mcp-Method', 'tools/call')
            && $r->hasHeader('Mcp-Name', 'get_site_info'));
    }

    public function test_sse_answers_pass_through(): void
    {
        $this->site();
        [$access] = $this->connect();

        $sse = "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":7,\"result\":{\"tools\":[]}}\n\n";
        $this->mcpAnswers[] = ['status' => 200, 'body' => $sse, 'headers' => ['Content-Type' => 'text/event-stream']];

        $response = $this->rpc($access)->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('Content-Type'));
        $this->assertSame($sse, $response->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function toolsAnswer(): array
    {
        $tools = array_map(fn (string $name): array => ['name' => $name, 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass]], array_merge(['get_site_info'], DeamonMcpGateway::CLAUDE_HIDDEN_TOOLS, ['list_pages']));

        return ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['tools' => $tools]];
    }

    private function makeClaude(): void
    {
        DeamonMcpConnection::query()->firstOrFail()->client->forceFill(['redirect_kind' => 'claude'])->save();
    }

    public function test_claude_connection_does_not_list_hidden_tools_json(): void
    {
        $this->site();
        [$access] = $this->connect();
        $this->makeClaude();

        $this->mcpAnswers[] = ['status' => 200, 'body' => $this->toolsAnswer()];
        $response = $this->rpc($access)->assertOk();

        $this->assertSame(['get_site_info', 'list_pages'], array_column($response->json('result.tools'), 'name'));
        $this->assertStringContainsString('"properties":{}', (string) $response->getContent());
    }

    public function test_claude_connection_does_not_list_hidden_tools_sse_and_batch(): void
    {
        $this->site();
        [$access] = $this->connect();
        $this->makeClaude();

        $sse = "event: message\ndata: ".json_encode($this->toolsAnswer())."\n\n";
        $this->mcpAnswers[] = ['status' => 200, 'body' => $sse, 'headers' => ['Content-Type' => 'text/event-stream']];
        $content = (string) $this->rpc($access)->assertOk()->getContent();
        $this->assertStringStartsWith("event: message\ndata: {", $content);
        $this->assertStringEndsWith("}\n\n", $content);
        foreach (DeamonMcpGateway::CLAUDE_HIDDEN_TOOLS as $name) {
            $this->assertStringNotContainsString($name, $content);
        }
        $this->assertStringContainsString('list_pages', $content);

        $this->mcpAnswers[] = ['status' => 200, 'body' => [$this->toolsAnswer(), ['jsonrpc' => '2.0', 'id' => 8, 'result' => ['ok' => true]]]];
        $batch = $this->rpc($access)->assertOk()->json();
        $this->assertSame(['get_site_info', 'list_pages'], array_column($batch[0]['result']['tools'], 'name'));
        $this->assertTrue($batch[1]['result']['ok']);

        // Unparseable answers pass through untouched.
        $broken = "data: {\"tools\":[\"scraping_start\"\n\n";
        $this->mcpAnswers[] = ['status' => 200, 'body' => $broken, 'headers' => ['Content-Type' => 'text/event-stream']];
        $this->assertSame($broken, $this->rpc($access)->assertOk()->getContent());
    }

    public function test_chatgpt_connection_hides_its_own_list_only(): void
    {
        $this->site();
        [$access] = $this->connect();
        $this->assertSame('chatgpt', DeamonMcpConnection::query()->firstOrFail()->client->redirect_kind);

        $this->mcpAnswers[] = ['status' => 200, 'body' => $this->toolsAnswer()];
        $names = array_column($this->rpc($access)->assertOk()->json('result.tools'), 'name');
        foreach (DeamonMcpGateway::CHATGPT_HIDDEN_TOOLS as $name) {
            $this->assertNotContains($name, $names);
        }
        $this->assertSame(['get_site_info', 'set_product_image_from_chat', 'list_pages'], $names);
    }

    public function test_other_clients_list_every_tool(): void
    {
        $this->site();
        [$access] = $this->connect();
        DeamonMcpConnection::query()->firstOrFail()->client->forceFill(['redirect_kind' => 'extra'])->save();

        $this->mcpAnswers[] = ['status' => 200, 'body' => $this->toolsAnswer()];
        $this->assertCount(count(DeamonMcpGateway::CLAUDE_HIDDEN_TOOLS) + 2, $this->rpc($access)->assertOk()->json('result.tools'));
    }
    public function test_claude_call_to_a_hidden_tool_never_reaches_the_site(): void
    {
        $this->site();
        [$access] = $this->connect();
        $this->makeClaude();
        $before = count(Http::recorded());

        $headers = ['Authorization' => 'Bearer '.$access, 'Accept' => 'application/json, text/event-stream'];
        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 'c1', 'method' => 'tools/call', 'params' => ['name' => 'scraping_start', 'arguments' => []]], $headers)
            ->assertOk()
            ->assertJsonPath('id', 'c1')
            ->assertJsonPath('error.code', -32602)
            ->assertJsonPath('error.message', 'Unknown tool: scraping_start');

        // A batch touching a hidden tool is refused as a whole.
        $this->postJson('/deamon/mcp', [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_site_info']],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'set_product_image_from_chat']],
        ], $headers)->assertOk()->assertJsonPath('id', null)->assertJsonPath('error.message', 'Unknown tool: set_product_image_from_chat');

        $this->assertCount($before, Http::recorded());
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');

        // Other tools still go through.
        $this->mcpAnswers[] = ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['content' => []]]];
        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'get_site_info']], $headers)->assertOk();
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');
    }

    public function test_chatgpt_call_to_a_hidden_tool_is_refused_but_chat_image_is_forwarded(): void
    {
        $this->site();
        [$access] = $this->connect();
        $headers = ['Authorization' => 'Bearer '.$access];

        foreach (['scraping_start', 'newsletter_send_campaign'] as $name) {
            $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => $name]], $headers)
                ->assertOk()->assertJsonPath('error.message', 'Unknown tool: '.$name);
        }
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');

        $this->mcpAnswers[] = ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 7, 'result' => ['content' => []]]];
        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'set_product_image_from_chat']], $headers)
            ->assertOk()->assertJsonPath('result.content', []);
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin' && str_contains($r->body(), 'set_product_image_from_chat'));
    }
    public function test_site_401_refreshes_once_and_retries(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->mcpAnswers[] = ['status' => 401, 'body' => ['error' => 'unauthorized']];
        $this->rpc($access)->assertOk()->assertJsonPath('result.tools.0.name', 'get_site_info');

        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/token'
            && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === $this->siteRefresh(1)
            && $r['client_id'] === 'dmcpc_plane_at_site');
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin' && $r->hasHeader('Authorization', 'Bearer '.$this->siteAccess(2)));

        $connection = DeamonMcpConnection::query()->sole();
        $this->assertSame($this->siteAccess(2), $connection->site_access_token);
        $this->assertSame($this->siteRefresh(2), $connection->site_refresh_token);
        $this->assertSame('active', $connection->status);
    }

    public function test_expiring_site_token_is_refreshed_before_forwarding(): void
    {
        $this->site();
        [$access] = $this->connect();
        DeamonMcpConnection::query()->update(['site_token_expires_at' => now()->addSeconds(10)]);

        $this->rpc($access)->assertOk();
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin' && $r->hasHeader('Authorization', 'Bearer '.$this->siteAccess(2)));
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin' && $r->hasHeader('Authorization', 'Bearer '.$this->siteAccess(1)));
    }

    public function test_refused_refresh_breaks_the_connection_and_asks_to_reconnect(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->mcpAnswers[] = ['status' => 401, 'body' => ['error' => 'unauthorized']];
        $this->refreshAnswers[] = ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'The connection was revoked.']];

        $this->rpc($access)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/deamon/mcp", error="invalid_token"');

        $connection = DeamonMcpConnection::query()->sole();
        $this->assertSame('broken', $connection->status);
        $this->assertNull($connection->site_access_token);
        $this->rpc($access)->assertUnauthorized();
    }

    public function test_site_down_during_refresh_keeps_the_connection(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->mcpAnswers[] = ['status' => 401, 'body' => []];
        $this->refreshAnswers[] = ['status' => 503, 'body' => []];

        $this->rpc($access)->assertStatus(502)->assertJsonPath('error.code', -32002)->assertJsonPath('id', 7);
        $this->assertSame('active', DeamonMcpConnection::query()->sole()->status);
    }

    public function test_site_that_is_no_longer_eligible_is_not_called(): void
    {
        $site = $this->site();
        [$access] = $this->connect();
        $site->forceFill(['last_health_payload' => ['deamon_version' => '1.9.0']])->save();

        $this->rpc($access)->assertStatus(503);
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');
    }

    public function test_rate_limit_per_connection(): void
    {
        $this->site();
        [$access] = $this->connect();
        $id = DeamonMcpConnection::query()->sole()->id;

        for ($i = 0; $i < DeamonMcpGateway::RATE_PER_MINUTE; $i++) {
            RateLimiter::hit('deamon-mcp-gateway:'.$id, 60);
        }

        $this->rpc($access)->assertStatus(429)->assertJsonPath('error.code', -32000)->assertHeader('Retry-After');
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');
    }

    public function test_body_size_limits(): void
    {
        $this->site();
        [$access] = $this->connect();

        $big = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"x":"'.str_repeat('a', DeamonMcpGateway::MAX_REQUEST_BYTES).'"}}';
        $this->call('POST', '/deamon/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$access,
            'CONTENT_TYPE' => 'application/json',
        ], $big)->assertStatus(413);

        $this->mcpAnswers[] = ['status' => 200, 'body' => str_repeat('b', DeamonMcpGateway::MAX_RESPONSE_BYTES + 1), 'headers' => ['Content-Type' => 'application/json']];
        $this->rpc($access)->assertStatus(502)->assertJsonPath('error.code', -32003);
    }

    public function test_openai_challenge_on_and_off(): void
    {
        $this->get('/.well-known/openai-apps-challenge')->assertNotFound();
        $this->get('/deamon/.well-known/openai-apps-challenge')->assertNotFound();

        DeamonMcpSetting::put(['openai_challenge_tokens' => ['tamik' => 'tamik-token']]);
        $this->get('/.well-known/openai-apps-challenge')->assertNotFound();

        $this->artisan('plane:openai-challenge', ['token' => 'deamon-token-123'])->assertSuccessful();
        foreach (['/.well-known/openai-apps-challenge', '/deamon/.well-known/openai-apps-challenge', 'https://mcp.codron.co/.well-known/openai-apps-challenge'] as $path) {
            $response = $this->get($path)->assertOk();
            $this->assertSame('deamon-token-123', $response->getContent());
            $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        }
        $this->assertSame(['tamik' => 'tamik-token', 'deamon' => 'deamon-token-123'], DeamonMcpSetting::current()->challengeTokens());

        $this->artisan('plane:openai-challenge', ['--clear' => true])->assertSuccessful();
        $this->get('/.well-known/openai-apps-challenge')->assertNotFound();
        $this->artisan('plane:openai-challenge', ['token' => 'has space'])->assertFailed();
    }

    public function test_base_url_command(): void
    {
        $this->artisan('plane:deamon-mcp-url', ['url' => 'https://mcp.codron.co'])
            ->expectsOutputToContain('https://mcp.codron.co/deamon/mcp')
            ->assertSuccessful();
        $this->assertSame('https://mcp.codron.co/deamon', DeamonMcpSetting::current()->public_base_url);

        $this->artisan('plane:deamon-mcp-url', ['url' => 'https://mcp.codron.co/otocore'])->assertFailed();
        $this->artisan('plane:deamon-mcp-url', ['--clear' => true])->assertSuccessful();
        $this->assertNull(DeamonMcpSetting::current()->public_base_url);
    }
}
