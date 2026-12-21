<?php

namespace Tests\Feature\DeamonMcpGateway;

use App\Http\Controllers\DeamonMcp\AuthorizeController;
use App\Models\AuditLog;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpSetting;
use App\Models\DeamonMcpSiteClient;
use App\Services\DeamonMcp\DeamonMcpConcurrency;
use App\Services\DeamonMcp\DeamonMcpGateway;
use App\Services\DeamonMcp\DeamonMcpSiteOAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Findings of the security review (H1–L5).
 */
class HardeningTest extends DeamonMcpGatewayTestCase
{
    // H1 ---------------------------------------------------------------

    public function test_parallel_calls_are_capped_per_connection_and_globally(): void
    {
        $this->site();
        [$access] = $this->connect();
        $id = (string) DeamonMcpConnection::query()->sole()->id;

        $held = [];
        for ($i = 0; $i < DeamonMcpConcurrency::PER_CONNECTION; $i++) {
            $held[] = tap(Cache::lock('deamon-mcp-inflight:connection:'.$id.':'.$i, 45))->get();
        }
        $this->rpc($access)->assertStatus(429)->assertHeader('Retry-After', '2');
        foreach ($held as $lock) {
            $lock->release();
        }

        $held = [];
        for ($i = 0; $i < DeamonMcpConcurrency::GLOBAL; $i++) {
            $held[] = tap(Cache::lock('deamon-mcp-inflight:global:'.$i, 45))->get();
        }
        $this->rpc($access)->assertStatus(503)->assertHeader('Retry-After', '5');
        foreach ($held as $lock) {
            $lock->release();
        }

        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');

        // Slots are released after every call, success or not.
        for ($i = 0; $i < DeamonMcpConcurrency::GLOBAL + 1; $i++) {
            $this->rpc($access)->assertOk();
        }
    }

    public function test_worst_case_request_stays_within_the_budget(): void
    {
        $this->assertSame(25, DeamonMcpGateway::TIMEOUT_SECONDS);
        $this->assertSame(5, DeamonMcpGateway::CONNECT_TIMEOUT_SECONDS);
        $this->assertSame(10, DeamonMcpSiteOAuth::REFRESH_TIMEOUT_SECONDS);
        // Every site call and refresh is cut to what is left of this budget.
        $this->assertLessThanOrEqual(40, DeamonMcpGateway::TOTAL_BUDGET_SECONDS);
        $this->assertGreaterThan(DeamonMcpGateway::TOTAL_BUDGET_SECONDS, DeamonMcpConcurrency::SLOT_TTL_SECONDS);
    }

    // H2 ---------------------------------------------------------------

    public function test_authorize_page_names_the_app_from_the_redirect_never_from_client_name(): void
    {
        $local = (string) $this->registerClient(['client_name' => 'ChatGPT', 'redirect_uris' => ['http://localhost:7777/callback']])->assertCreated()->json('client_id');
        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($local, ['redirect_uri' => 'http://localhost:7777/callback'])))
            ->assertOk()
            ->assertSee('Deamon sitenizi bağlayın')
            ->assertDontSee("ChatGPT'ye bağlayın")
            ->assertSee('Bu bilgisayardaki bir uygulama')
            ->assertSee('Bağlantıyı az önce kendiniz başlatmadıysanız');

        $claude = (string) $this->registerClient(['client_name' => 'Totally ChatGPT', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated()->json('client_id');
        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($claude, ['redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'])))
            ->assertOk()
            ->assertSee('Claude, Deamon')
            ->assertDontSee('Totally')
            ->assertDontSee('Bağlantıyı az önce kendiniz başlatmadıysanız');

        $chatgpt = (string) $this->registerClient()->json('client_id');
        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($chatgpt)))
            ->assertOk()->assertSee("Deamon sitenizi ChatGPT'ye bağlayın");
    }

    public function test_redirect_removed_from_the_extra_list_stops_working(): void
    {
        DeamonMcpSetting::put(['extra_redirect_uris' => ['https://tool.example/cb']]);
        $client = (string) $this->registerClient(['client_name' => 'Tool', 'redirect_uris' => ['https://tool.example/cb']])->assertCreated()->json('client_id');
        DeamonMcpSetting::put(['extra_redirect_uris' => null]);

        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($client, ['redirect_uri' => 'https://tool.example/cb'])))
            ->assertStatus(400);
    }

    // M1 ---------------------------------------------------------------

    public function test_site_origin_change_breaks_the_connection(): void
    {
        $site = $this->site();
        $site->domains()->create(['domain' => 'www.shop.example.test', 'is_primary' => false]);
        [$access] = $this->connect();
        $this->assertSame(self::SITE, DeamonMcpConnection::query()->sole()->site_origin);

        DeamonMcpSiteClient::query()->update(['base_url' => 'https://www.shop.example.test']);

        $this->rpc($access)->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $connection = DeamonMcpConnection::query()->sole();
        $this->assertSame('broken', $connection->status);
        $this->assertSame('origin_changed', $connection->status_reason);
        Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '.test/mcp/admin'));
    }

    // M2 ---------------------------------------------------------------

    public function test_body_is_not_read_without_a_valid_bearer_and_limits_are_tight(): void
    {
        $big = str_repeat('a', DeamonMcpGateway::MAX_REQUEST_BYTES + 10);
        $this->call('POST', '/deamon/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json'], $big)->assertUnauthorized();

        $this->site();
        [$access] = $this->connect();

        $this->assertSame(2 * 1024 * 1024, DeamonMcpGateway::MAX_REQUEST_BYTES);
        $this->assertSame(8 * 1024 * 1024, DeamonMcpGateway::MAX_RESPONSE_BYTES);

        // No Content-Length (chunked): still cut at the cap.
        $this->call('POST', '/deamon/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$access, 'CONTENT_TYPE' => 'application/json'], $big)
            ->assertStatus(413);
        $this->call('POST', '/deamon/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$access, 'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) (DeamonMcpGateway::MAX_REQUEST_BYTES + 1)], '{}')
            ->assertStatus(413);
        Http::assertNotSent(fn (Request $r): bool => $r->url() === self::SITE.'/mcp/admin');
    }

    // M4 ---------------------------------------------------------------

    public function test_flow_uses_its_own_path_scoped_cookie_not_the_plane_session(): void
    {
        $clientId = (string) $this->registerClient()->json('client_id');
        $page = $this->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))->assertOk();

        $cookie = collect($page->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === AuthorizeController::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('/deamon', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertNull(collect($page->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === config('session.cookie')));
        $this->assertNull(collect($page->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'XSRF-TOKEN'));

        // The form token must match the binding cookie and the request.
        $this->site();
        $pending = $this->openPage($clientId);
        $this->browser()->post('/deamon/oauth/authorize/'.$pending, ['site' => self::SITE_HOST])->assertStatus(400);
        $this->browser()->post('/deamon/oauth/authorize/'.$pending, ['site' => self::SITE_HOST, '_form' => AuthorizeController::formToken(str_repeat('z', 40), $pending)])->assertStatus(400);
        $this->submitSite($pending, ['site' => self::SITE_HOST])->assertRedirect();
    }

    // L1 ---------------------------------------------------------------

    public function test_only_json_and_sse_answers_pass_and_nosniff_is_set(): void
    {
        $this->site();
        [$access] = $this->connect();

        $this->rpc($access)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->mcpAnswers[] = ['status' => 200, 'body' => '<script>alert(1)</script>', 'headers' => ['Content-Type' => 'text/html']];
        $this->rpc($access)->assertStatus(502)->assertJsonPath('error.code', -32004)->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->mcpAnswers[] = ['status' => 200, 'body' => '{"jsonrpc":"2.0","id":7,"result":{}}', 'headers' => ['Content-Type' => 'application/json; charset=utf-8']];
        $this->rpc($access)->assertOk();
    }

    // L2 ---------------------------------------------------------------

    public function test_a_failed_pkce_check_does_not_burn_the_code(): void
    {
        $this->site();
        [$clientId, , $state] = $this->startAtSite();
        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]));
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $query);

        $form = ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $query['code'], 'redirect_uri' => self::CHATGPT_REDIRECT];
        $this->post('/deamon/oauth/token', $form + ['code_verifier' => str_repeat('w', 64)])->assertStatus(400);
        $this->post('/deamon/oauth/token', ['redirect_uri' => 'https://chatgpt.com/x'] + $form + ['code_verifier' => self::verifier()])->assertStatus(400);
        $this->post('/deamon/oauth/token', $form + ['code_verifier' => self::verifier()])->assertOk();
        $this->assertSame('active', DeamonMcpConnection::query()->sole()->status);
    }

    // L5 ---------------------------------------------------------------

    public function test_failed_exchanges_and_reuse_revocations_are_audited(): void
    {
        $site = $this->site();
        $this->codeAnswer = ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'nope']];
        [, , $state] = $this->startAtSite();
        $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))->assertStatus(502);

        $row = AuditLog::query()->where('action', 'deamon_mcp.site_exchange_failed')->sole();
        $this->assertSame((string) $site->id, $row->subject_id);
        $this->assertSame('invalid_grant', $row->after['site_error']);

        $this->codeAnswer = null;
        [, $refresh, $clientId] = $this->connect();
        $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh])->assertOk();
        $this->travel(31)->seconds();
        $this->post('/deamon/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh])->assertStatus(400);

        $revoked = AuditLog::query()->where('action', 'deamon_mcp.revoked')->sole();
        $this->assertSame('refresh_reuse', $revoked->after['reason']);
    }
}
