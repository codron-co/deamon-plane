<?php

namespace Tests\Feature\DeamonMcpGateway;

use App\Enums\CmsPublishStatus;
use App\Enums\SiteStatus;
use App\Http\Controllers\DeamonMcp\AuthorizeController;
use App\Models\Site;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Shared fake CMS (one site, `shop.example.test`) and the ChatGPT side of the flow.
 */
abstract class DeamonMcpGatewayTestCase extends TestCase
{
    use RefreshDatabase;

    protected const CHATGPT_REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected const BINDING = 'bindingbindingbindingbindingbindingbindi';

    protected const SITE_HOST = 'shop.example.test';

    protected const SITE = 'https://shop.example.test';

    /** @var list<array{status: int, body: mixed, headers?: array<string, string>}> */
    protected array $mcpAnswers = [];

    /** @var list<array{status: int, body: array<string, mixed>}> */
    protected array $refreshAnswers = [];

    /** @var array{status: int, body: array<string, mixed>}|null */
    protected ?array $codeAnswer = null;

    protected int $siteTokenSerial = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        $this->fakeSite();
        // Symfony's test requests send "en-us" by default; start from no language preference.
        $this->withHeader('Accept-Language', '');
    }

    protected function site(array $attributes = []): Site
    {
        return Site::factory()->withSecrets()->create(array_merge([
            'slug' => 'shop',
            'name' => 'Shop',
            'status' => SiteStatus::Active,
            'cms_site_status' => CmsPublishStatus::Published,
            'primary_domain' => self::SITE_HOST,
            'agent_base_url' => self::SITE,
            'last_health_payload' => ['ok' => true, 'deamon_version' => '2.0.0'],
        ], $attributes));
    }

    protected function fakeSite(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($url === self::SITE.'/.well-known/oauth-protected-resource/mcp/admin') {
                return Http::response(['resource' => self::SITE.'/mcp/admin', 'authorization_servers' => [self::SITE]]);
            }

            if ($url === self::SITE.'/oauth/mcp/register') {
                return Http::response(['client_id' => 'dmcpc_plane_at_site', 'token_endpoint_auth_method' => 'none'], 201);
            }

            if ($url === self::SITE.'/oauth/mcp/token') {
                $grant = $request['grant_type'] ?? null;
                if ($grant === 'authorization_code') {
                    return $this->codeAnswer !== null
                        ? Http::response($this->codeAnswer['body'], $this->codeAnswer['status'])
                        : Http::response($this->siteTokens(), 200);
                }

                $answer = array_shift($this->refreshAnswers) ?? ['status' => 200, 'body' => $this->siteTokens()];

                return Http::response($answer['body'], $answer['status']);
            }

            if ($url === self::SITE.'/oauth/mcp/revoke') {
                return Http::response([], 200);
            }

            if ($url === self::SITE.'/mcp/admin') {
                $answer = array_shift($this->mcpAnswers) ?? ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => [['name' => 'get_site_info']]]]];

                return Http::response($answer['body'], $answer['status'], $answer['headers'] ?? []);
            }

            return null;
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function siteTokens(): array
    {
        $n = $this->siteTokenSerial++;

        return [
            'access_token' => 'dmcp_siteaccess'.$n.str_repeat('a', 30),
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'dmcpr_siterefresh'.$n.str_repeat('r', 30),
            'scope' => 'mcp:admin offline_access',
        ];
    }

    protected function siteAccess(int $n): string
    {
        return 'dmcp_siteaccess'.$n.str_repeat('a', 30);
    }

    protected function siteRefresh(int $n): string
    {
        return 'dmcpr_siterefresh'.$n.str_repeat('r', 30);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function registerClient(array $overrides = []): TestResponse
    {
        return $this->postJson('/deamon/oauth/register', array_merge([
            'client_name' => 'ChatGPT',
            'redirect_uris' => [self::CHATGPT_REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], $overrides));
    }

    protected static function verifier(): string
    {
        return str_repeat('v', 64);
    }

    protected static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    protected function authorizeParams(string $clientId, array $overrides = []): array
    {
        return array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CHATGPT_REDIRECT,
            'code_challenge' => self::challenge(self::verifier()),
            'code_challenge_method' => 'S256',
            'state' => 'chatgpt-state-123',
            'scope' => 'mcp:deamon offline_access',
            'resource' => 'http://localhost/deamon/mcp',
        ], $overrides);
    }

    protected function browser(string $binding = self::BINDING): static
    {
        return $this->withUnencryptedCookie(AuthorizeController::COOKIE, $binding);
    }

    /**
     * @param  array<string, string>  $form
     */
    protected function submitSite(string $pending, array $form, string $binding = self::BINDING): TestResponse
    {
        return $this->browser($binding)->post('/deamon/oauth/authorize/'.$pending, $form + [
            '_form' => AuthorizeController::formToken($binding, $pending),
        ]);
    }

    protected function pendingFrom(TestResponse $page): string
    {
        preg_match('#/deamon/oauth/authorize/([0-9a-zA-Z]{26})#', (string) $page->getContent(), $m);
        $this->assertArrayHasKey(1, $m);

        return $m[1];
    }

    protected function openPage(string $clientId, array $overrides = []): string
    {
        return $this->pendingFrom($this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId, $overrides)))->assertOk());
    }

    /**
     * DCR → authorize page → site address → site consent redirect. Returns [client_id, pending id, site state].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function startAtSite(string $address = 'shop.example.test'): array
    {
        $clientId = (string) $this->registerClient()->assertCreated()->json('client_id');

        $pending = $this->openPage($clientId);

        $redirect = $this->submitSite($pending, ['site' => $address]);
        $redirect->assertRedirect();
        $location = (string) $redirect->headers->get('Location');
        $this->assertStringStartsWith(self::SITE.'/admin/oauth/mcp/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return [$clientId, $pending, (string) $query['state']];
    }

    /**
     * The whole flow up to Plane's token answer. Returns [access, refresh, client_id].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function connect(): array
    {
        [$clientId, , $state] = $this->startAtSite();

        $back = $this->browser()->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'site-code', 'state' => $state, 'iss' => self::SITE]));
        $back->assertRedirect();
        parse_str((string) parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY), $query);

        $tokens = $this->post('/deamon/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $query['code'],
            'redirect_uri' => self::CHATGPT_REDIRECT,
            'code_verifier' => self::verifier(),
            'resource' => 'http://localhost/deamon/mcp',
        ])->assertOk();

        return [(string) $tokens->json('access_token'), (string) $tokens->json('refresh_token'), $clientId];
    }

    protected function rpc(string $token, string $method = 'tools/list', array $headers = []): TestResponse
    {
        return $this->postJson('/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => new \stdClass], $headers + [
            'Authorization' => 'Bearer '.$token,
        ]);
    }
}
