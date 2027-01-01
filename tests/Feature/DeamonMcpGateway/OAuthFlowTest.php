<?php

namespace Tests\Feature\DeamonMcpGateway;

use App\Models\DeamonMcpAuthorization;
use App\Models\DeamonMcpClient;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpRefreshToken;
use App\Models\DeamonMcpSetting;
use App\Models\DeamonMcpSiteClient;
use App\Services\DeamonMcp\DeamonMcpOAuthServer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class OAuthFlowTest extends DeamonMcpGatewayTestCase
{
    public function test_full_flow_links_the_site_and_forwards_tools_list(): void
    {
        $site = $this->site();

        [$clientId, $pending, $state] = $this->startAtSite('https://www.shop.example.test/admin');

        // Plane registered itself at the site once, without a brand name, with its own callback.
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/register'
            && $r['client_name'] === 'CodRon Deamon Bağlantısı'
            && $r['redirect_uris'] === ['http://localhost/deamon/oauth/site-callback']);
        $this->assertSame('dmcpc_plane_at_site', DeamonMcpSiteClient::query()->where('site_id', $site->id)->value('client_id'));

        // The site authorize redirect carries PKCE S256, Plane's state and redirect_uri.
        $row = DeamonMcpAuthorization::query()->findOrFail($pending);
        $verifier = (string) $row->site_code_verifier;
        $this->assertSame(hash('sha256', $state), $row->site_state_hash);
        $this->assertNotSame($verifier, DB::table('deamon_mcp_authorizations')->where('id', $pending)->value('site_code_verifier'));

        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'site-code', 'state' => $state, 'iss' => self::SITE]));
        $location = (string) $back->headers->get('Location');
        $this->assertStringStartsWith(self::CHATGPT_REDIRECT.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('chatgpt-state-123', $query['state']);
        $this->assertSame('http://localhost/deamon', $query['iss']);

        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/token'
            && $r['grant_type'] === 'authorization_code'
            && $r['code'] === 'site-code'
            && $r['client_id'] === 'dmcpc_plane_at_site'
            && $r['redirect_uri'] === 'http://localhost/deamon/oauth/site-callback'
            && $r['code_verifier'] === $verifier
            && $r['resource'] === self::SITE.'/mcp/admin');

        $tokens = $this->post('/deamon/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $query['code'],
            'redirect_uri' => self::CHATGPT_REDIRECT,
            'code_verifier' => self::verifier(),
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $access = (string) $tokens->json('access_token');
        $this->assertStringStartsWith('dgw_', $access);
        $this->assertStringStartsWith('dgwr_', (string) $tokens->json('refresh_token'));
        $this->assertSame(3600, $tokens->json('expires_in'));

        $this->rpc($access)
            ->assertOk()
            ->assertJsonPath('result.tools.0.name', 'get_site_info');

        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin'
            && $r->hasHeader('Authorization', 'Bearer '.$this->siteAccess(1))
            && $r['method'] === 'tools/list');

        $connection = DeamonMcpConnection::query()->sole();
        $this->assertSame($site->id, $connection->site_id);
        $this->assertNotNull($connection->last_used_at);
        $this->assertSame('active', $connection->status);
    }

    public function test_tokens_are_stored_encrypted_or_hashed_never_plain(): void
    {
        $this->site();
        [$access, $refresh] = $this->connect();

        $dump = json_encode([
            DB::table('deamon_mcp_connections')->get(),
            DB::table('deamon_mcp_refresh_tokens')->get(),
            DB::table('deamon_mcp_authorizations')->get(),
            DB::table('audit_logs')->get(),
        ]);

        foreach ([$access, $refresh, $this->siteAccess(1), $this->siteRefresh(1), 'site-code'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $dump);
        }

        $row = DB::table('deamon_mcp_connections')->first();
        $this->assertSame(hash('sha256', $access), $row->access_token_hash);
        $this->assertSame($this->siteAccess(1), DeamonMcpConnection::query()->sole()->site_access_token);
        $this->assertSame(1, DeamonMcpRefreshToken::query()->where('token_hash', hash('sha256', $refresh))->count());
    }

    public function test_discovery_documents_follow_the_configured_base_url(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/deamon/mcp')
            ->assertOk()
            ->assertJsonPath('resource', 'http://localhost/deamon/mcp')
            ->assertJsonPath('authorization_servers.0', 'http://localhost/deamon');

        DeamonMcpSetting::put(['public_base_url' => 'https://mcp.codron.co/deamon']);

        foreach (['/.well-known/oauth-authorization-server/deamon', '/deamon/.well-known/oauth-authorization-server'] as $path) {
            $this->getJson($path)
                ->assertOk()
                ->assertJsonPath('issuer', 'https://mcp.codron.co/deamon')
                ->assertJsonPath('authorization_endpoint', 'https://mcp.codron.co/deamon/oauth/authorize')
                ->assertJsonPath('token_endpoint', 'https://mcp.codron.co/deamon/oauth/token')
                ->assertJsonPath('registration_endpoint', 'https://mcp.codron.co/deamon/oauth/register')
                ->assertJsonPath('revocation_endpoint', 'https://mcp.codron.co/deamon/oauth/revoke')
                ->assertJsonPath('code_challenge_methods_supported', ['S256']);
        }

        foreach (['/.well-known/oauth-protected-resource/deamon/mcp', '/deamon/.well-known/oauth-protected-resource', '/deamon/.well-known/oauth-protected-resource/mcp'] as $path) {
            $this->getJson($path)->assertOk()->assertJsonPath('resource', 'https://mcp.codron.co/deamon/mcp');
        }

        // Host-agnostic: the same routes answer on the gateway host.
        $this->getJson('https://mcp.codron.co/deamon/.well-known/oauth-authorization-server')->assertOk();

        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://mcp.codron.co/.well-known/oauth-protected-resource/deamon/mcp"');

        // Plane's root well-known stays free for other products.
        $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
    }

    public function test_base_url_validation(): void
    {
        $this->assertSame('https://mcp.codron.co/deamon', DeamonMcpSetting::normalizeBaseUrl('https://mcp.codron.co'));
        $this->assertSame('https://mcp.codron.co/deamon', DeamonMcpSetting::normalizeBaseUrl('https://MCP.codron.co/deamon/'));
        $this->assertNull(DeamonMcpSetting::normalizeBaseUrl('http://mcp.codron.co/deamon'));
        $this->assertNull(DeamonMcpSetting::normalizeBaseUrl('https://mcp.codron.co/tamik'));
        $this->assertNull(DeamonMcpSetting::normalizeBaseUrl('https://user:pw@mcp.codron.co'));
    }

    public function test_unknown_domain_gets_a_friendly_error_without_calling_anyone(): void
    {
        $this->site();
        $clientId = (string) $this->registerClient()->json('client_id');
        $pending = $this->openPage($clientId);

        $this->submitSite($pending, ['site' => 'izyem.com'])
            ->assertStatus(422)
            ->assertSee('Bu adres bir Deamon sitesi değil ya da henüz bu özelliğe sahip değil.')
            ->assertDontSee('shop.example.test');

        Http::assertNothingSent();
    }

    public function test_ineligible_sites_are_refused_without_calling_them(): void
    {
        foreach ([
            ['last_health_payload' => ['deamon_version' => '1.2.132']],
            ['cms_site_status' => 'draft'],
            ['status' => 'stopped'],
        ] as $i => $attributes) {
            $this->site(['slug' => 'shop'.$i, 'primary_domain' => "s{$i}.example.test"] + $attributes);
            $clientId = (string) $this->registerClient()->json('client_id');
            $pending = $this->openPage($clientId);

            $this->submitSite($pending, ['site' => "s{$i}.example.test"])
                ->assertStatus(422)
                ->assertSee('Bu adres bir Deamon sitesi değil');
        }

        Http::assertNothingSent();
    }

    public function test_site_without_mcp_metadata_on_its_own_host_is_refused(): void
    {
        // No version reported: the probe decides. A document naming another host is ignored.
        $this->site(['last_health_payload' => null, 'primary_domain' => 'other.example.test', 'slug' => 'other']);
        Http::fake(['*other.example.test/*' => Http::response(['resource' => 'https://evil.example/mcp/admin', 'authorization_servers' => ['https://evil.example']])]);

        $clientId = (string) $this->registerClient()->json('client_id');
        $pending = $this->openPage($clientId);

        $this->submitSite($pending, ['site' => 'other.example.test'])->assertStatus(422);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'evil.example'));
        $this->assertSame(0, DeamonMcpSiteClient::query()->count());
    }

    public function test_client_supplied_urls_are_ignored(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'url' => 'https://evil.example/mcp'], [
            'Authorization' => 'Bearer '.$access,
            'X-Site-Url' => 'https://evil.example',
            'Host' => 'evil.example',
        ])->assertOk();

        Http::assertNotSent(fn (Request $r): bool => ! str_starts_with($r->url(), self::SITE.'/'));
    }

    public function test_pkce_mismatch_is_rejected(): void
    {
        $this->site();
        [$clientId, , $state] = $this->startAtSite();
        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]));
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->post('/deamon/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $query['code'],
            'redirect_uri' => self::CHATGPT_REDIRECT, 'code_verifier' => str_repeat('w', 64),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_code_reuse_is_rejected_and_revokes_the_connection(): void
    {
        $this->site();
        [$clientId, , $state] = $this->startAtSite();
        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]));
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $query);

        $form = [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $query['code'],
            'redirect_uri' => self::CHATGPT_REDIRECT, 'code_verifier' => self::verifier(),
        ];
        $access = (string) $this->post('/deamon/oauth/token', $form)->assertOk()->json('access_token');
        $this->post('/deamon/oauth/token', $form)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame('revoked', DeamonMcpConnection::query()->sole()->status);
        $this->rpc($access)->assertUnauthorized();
    }

    public function test_redirect_uri_must_match(): void
    {
        $this->site();
        $clientId = (string) $this->registerClient()->json('client_id');

        // Unregistered redirect: error page, never a redirect.
        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId, ['redirect_uri' => 'https://evil.example/cb'])))
            ->assertStatus(400)
            ->assertSee('Dönüş adresi');

        // Other errors go back to the registered redirect with the state.
        $bad = $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId, ['code_challenge_method' => 'plain'])));
        $this->assertStringStartsWith(self::CHATGPT_REDIRECT.'?error=invalid_request', (string) $bad->headers->get('Location'));

        [$clientId, , $state] = $this->startAtSite();
        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]));
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->post('/deamon/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $query['code'],
            'redirect_uri' => 'https://chatgpt.com/other', 'code_verifier' => self::verifier(),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_refresh_rotates_and_reuse_after_grace_revokes_the_chain(): void
    {
        $this->site();
        [, $refresh, $clientId] = $this->connect();

        $second = $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh])->assertOk();
        $refresh2 = (string) $second->json('refresh_token');
        $this->assertNotSame($refresh, $refresh2);

        // Within 30 s the old one may be retried once (lost answer): successor dies, new pair.
        $retry = $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh])->assertOk();
        $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh2])
            ->assertStatus(400);
        $refresh3 = (string) $retry->json('refresh_token');
        $access3 = (string) $retry->json('access_token');
        $this->rpc($access3)->assertOk();

        $this->travel(31)->seconds();
        $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame('revoked', DeamonMcpConnection::query()->sole()->status);
        $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh3])->assertStatus(400);
        $this->rpc($access3)->assertUnauthorized();
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/revoke');
    }

    public function test_registration_hardening(): void
    {
        $this->registerClient(['client_name' => 'ChatGPT', 'redirect_uris' => ['https://evil.example/cb']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->registerClient(['client_name' => 'Open AI helper', 'redirect_uris' => ['https://evil.example/cb']])
            ->assertStatus(400);
        $this->registerClient(['redirect_uris' => ['https://chаtgpt.com/cb']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->registerClient(['redirect_uris' => ['http://evil.example/cb']])->assertStatus(400);
        $this->registerClient(['redirect_uris' => ['https://chatgpt.com/'.str_repeat('a', 520)]])->assertStatus(400);
        $this->registerClient(['redirect_uris' => [['nested']]])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
        $this->registerClient(['grant_types' => 'authorization_code'])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
        $this->registerClient(['redirect_uris' => ['https://chatgpt.com/cb#frag']])->assertStatus(400);
        $this->registerClient(['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost:3334/cb']])->assertCreated();
        $this->app['cache']->store()->flush(); // route throttle (10/min)

        // Only the known redirect URIs (and loopback, and the Super Admin's extra list).
        $this->registerClient(['client_name' => 'My tool', 'redirect_uris' => ['https://tool.example/cb']])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->registerClient(['redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect/x']])->assertStatus(400);
        $this->registerClient(['redirect_uris' => ['https://chatgpt.com/connector/oauth/abc_123-XY']])->assertCreated();
        $this->registerClient(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback']])->assertCreated();
        $this->registerClient(['client_name' => 'Cursor', 'redirect_uris' => ['http://127.0.0.1:61234/oauth/callback', 'http://[::1]:5000/callback']])->assertCreated();

        DeamonMcpSetting::put(['extra_redirect_uris' => ['https://tool.example/cb']]);
        $this->registerClient(['client_name' => 'My tool', 'redirect_uris' => ['https://tool.example/cb']])->assertCreated();
        $this->registerClient(['client_name' => 'ChatGPT helper', 'redirect_uris' => ['https://tool.example/cb']])->assertStatus(400);
    }

    public function test_registration_caps_unused_clients_per_network(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])->registerClient()->assertCreated();
            $this->app['cache']->store()->flush(); // the route throttle (10/min) is not what is tested here
        }

        // Same /24, another address: refused. Another /24: fine.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->registerClient()->assertStatus(429)->assertJsonPath('error', 'too_many_registrations');
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.5'])->registerClient()->assertCreated();

        $this->assertSame('10.0.0.0/24', DeamonMcpOAuthServer::networkOf('10.0.0.200'));
        $this->assertSame(DeamonMcpOAuthServer::networkOf('2001:db8:1:2::1'), DeamonMcpOAuthServer::networkOf('2001:db8:1:2:ffff::9'));
        $this->assertNotSame(DeamonMcpOAuthServer::networkOf('2001:db8:1:2::1'), DeamonMcpOAuthServer::networkOf('2001:db8:1:3::1'));

        // Never-used registrations are pruned after an hour.
        $this->travel(61)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->registerClient()->assertCreated();
        $this->assertSame(1, DeamonMcpClient::query()->count());
    }

    public function test_claude_registrations_from_anthropic_egress_skip_the_network_cap(): void
    {
        $claude = ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']];
        $cap = DeamonMcpOAuthServer::MAX_UNUSED_CLIENTS_PER_NET_PER_DAY;

        // Anthropic egress (160.79.104.0/21, 153.61.208.0/20): more than the per-/24 cap is fine.
        for ($i = 1; $i <= $cap + 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '160.79.104.'.$i])->registerClient($claude)->assertCreated();
            $this->app['cache']->store()->flush();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '153.61.223.254'])->registerClient($claude)->assertCreated();

        // A ChatGPT (or any non-Claude) registration from the same /24 is still capped.
        $this->withServerVariables(['REMOTE_ADDR' => '160.79.104.200'])->registerClient()->assertStatus(429)->assertJsonPath('error', 'too_many_registrations');

        $this->assertTrue(DeamonMcpOAuthServer::skipsNetworkCap('claude', '160.79.111.255'));
        $this->assertFalse(DeamonMcpOAuthServer::skipsNetworkCap('claude', '160.79.112.1'));
        $this->assertFalse(DeamonMcpOAuthServer::skipsNetworkCap('chatgpt', '160.79.104.1'));
        $this->assertFalse(DeamonMcpOAuthServer::skipsNetworkCap('claude', '2001:db8::1'));
        $this->assertFalse(DeamonMcpOAuthServer::skipsNetworkCap('claude', null));
    }

    public function test_claude_registrations_from_other_networks_are_still_capped(): void
    {
        $claude = ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']];
        for ($i = 1; $i <= DeamonMcpOAuthServer::MAX_UNUSED_CLIENTS_PER_NET_PER_DAY; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])->registerClient($claude)->assertCreated();
            $this->app['cache']->store()->flush();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->registerClient($claude)->assertStatus(429)->assertJsonPath('error', 'too_many_registrations');
    }

    public function test_claude_per_kind_cap_still_applies_from_anthropic_egress(): void
    {
        $max = DeamonMcpOAuthServer::MAX_UNUSED_CLIENTS_PER_KIND['claude'];
        for ($i = 0; $i < $max; $i++) {
            DeamonMcpClient::query()->create(['client_id' => 'dgwc_c'.$i, 'name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'redirect_kind' => 'claude']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '160.79.104.10'])
            ->registerClient(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])
            ->assertStatus(429);
    }

    public function test_loopback_registrations_cannot_use_up_chatgpt_room(): void
    {
        $max = DeamonMcpOAuthServer::MAX_UNUSED_CLIENTS_PER_KIND['loopback'];
        for ($i = 0; $i < $max; $i++) {
            DeamonMcpClient::query()->create(['client_id' => 'dgwc_l'.$i, 'name' => 'x', 'redirect_uris' => ['http://localhost/cb'], 'redirect_kind' => 'loopback']);
        }

        $this->registerClient(['redirect_uris' => ['http://localhost:9999/callback']])->assertStatus(429);
        $this->registerClient()->assertCreated();
    }

    public function test_tampered_or_foreign_state_on_site_callback_is_refused(): void
    {
        $this->site();
        [, , $state] = $this->startAtSite();

        $this->browser()->get('/deamon/oauth/site-callback?code=c&state=wrong')->assertStatus(400);
        // Another browser (session) cannot finish this request.
        $this->browser(str_repeat('x', 40))
            ->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))->assertStatus(400);
        // Mix-up defense: the answer must come from the site's own issuer.
        $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state, 'iss' => 'https://evil.example']))
            ->assertStatus(400);

        $this->assertSame(0, DeamonMcpConnection::query()->count());
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/token');

        // The genuine answer still works, exactly once.
        $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))->assertRedirect();
        $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))->assertStatus(400);
    }

    public function test_site_denial_returns_access_denied_to_chatgpt(): void
    {
        $this->site();
        [, , $state] = $this->startAtSite();

        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['error' => 'access_denied', 'state' => $state]));
        $location = (string) $back->headers->get('Location');
        $this->assertStringStartsWith(self::CHATGPT_REDIRECT.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('chatgpt-state-123', $query['state']);
        $this->assertSame(0, DeamonMcpConnection::query()->count());
    }

    public function test_site_refusing_the_code_shows_its_reason(): void
    {
        $this->site();
        $this->codeAnswer = ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'Paketinizde en çok 2 bağlantı var.']];
        [, , $state] = $this->startAtSite();

        $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))
            ->assertStatus(502)
            ->assertSee('Paketinizde en çok 2 bağlantı var.')
            ->assertSee('error=access_denied', false);
        $this->assertSame(0, DeamonMcpConnection::query()->count());
    }

    public function test_expired_pending_request_is_refused(): void
    {
        $this->site();
        $clientId = (string) $this->registerClient()->json('client_id');
        $pending = $this->openPage($clientId);

        $this->travel(16)->minutes();
        $this->submitSite($pending, ['site' => self::SITE_HOST])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_revoke_endpoint_disables_the_connection(): void
    {
        $this->site();
        [$access, , $clientId] = $this->connect();

        $this->post('/deamon/oauth/revoke', ['token' => $access, 'client_id' => $clientId])->assertOk();
        $this->rpc($access)->assertUnauthorized();
        $this->assertSame('revoked', DeamonMcpConnection::query()->sole()->status);
        $this->assertNull(DeamonMcpConnection::query()->sole()->site_refresh_token);
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/revoke' && $r['token'] === $this->siteRefresh(1));
    }
}
