<?php

namespace Tests\Feature\InstagramLive;

use App\Models\InstagramLiveConnection;
use App\Models\InstagramLiveSetting;
use App\Models\Site;
use App\Support\ControlPlaneAgentSignature;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SitePackages\SitePackageTestCase;

abstract class InstagramLiveTestCase extends SitePackageTestCase
{
    protected const SECRET = 'fbappsecret0123456789';

    protected const PAGE_TOKEN = 'EAApagetokenAAA';

    protected const USER_TOKEN = 'EAAuserlongtokenBBB';

    protected const RETURN_URL = 'https://shop.example.test/admin/app-notifications';

    /** Answer of the live_media edge; a closure gets the request. */
    protected mixed $liveMedia = ['data' => []];

    /** @var list<array<string, mixed>> pages the person manages */
    protected array $pages = [];

    /** @var list<string> */
    protected array $granted = ['instagram_basic', 'pages_show_list', 'pages_read_engagement'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->pages = [self::page('1', '17841400000000001', 'magaza')];
    }

    /** @return array<string, mixed> */
    protected static function page(string $id, ?string $instagram, string $username = '', string $token = self::PAGE_TOKEN): array
    {
        return ['id' => $id, 'name' => 'Sayfa '.$id, 'access_token' => $token]
            + ($instagram === null ? [] : ['instagram_business_account' => ['id' => $instagram, 'username' => $username]]);
    }

    protected function ready(bool $open = false): void
    {
        InstagramLiveSetting::current()->fill(['app_id' => '9988776655', 'app_secret' => self::SECRET, 'open_to_all' => $open])->save();
    }

    protected function allow(Site $site): InstagramLiveConnection
    {
        $connection = InstagramLiveConnection::forSite($site);
        $connection->forceFill(['allowed_at' => now()])->save();

        return $connection;
    }

    protected function connected(Site $site, string $instagram = '17841400000000001', string $person = '555', string $token = self::PAGE_TOKEN): InstagramLiveConnection
    {
        $connection = $this->allow($site);
        $connection->forceFill([
            'state' => InstagramLiveConnection::CONNECTED, 'page_id' => '1', 'ig_user_id' => $instagram, 'username' => 'magaza',
            'fb_user_id' => $person, 'access_token' => $token, 'connected_at' => now(),
        ])->save();

        return $connection;
    }

    protected function fakeMeta(): void
    {
        Http::fake(['https://graph.facebook.com/*' => function (Request $request): mixed {
            $path = (string) preg_replace('~^/v[\d.]+~', '', (string) parse_url($request->url(), PHP_URL_PATH));
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $path === '/oauth/access_token' => Http::response(isset($query['fb_exchange_token'])
                    ? ['access_token' => self::USER_TOKEN, 'expires_in' => 5184000]
                    : ['access_token' => 'EAAusershorttoken', 'expires_in' => 3600]),
                $path === '/me/permissions' => Http::response(['data' => array_map(static fn (string $name): array => ['permission' => $name, 'status' => 'granted'], $this->granted)]),
                $path === '/me' => Http::response(['id' => '555']),
                $path === '/me/accounts' => Http::response(['data' => $this->pages]),
                str_ends_with($path, '/live_media') => $this->liveMedia instanceof Closure
                    ? ($this->liveMedia)($request)
                    : Http::response($this->liveMedia),
                $request->method() === 'DELETE' && str_ends_with($path, '/permissions') => Http::response(['success' => true]),
                default => Http::response(['error' => ['code' => 1, 'message' => 'unexpected '.$path]], 500),
            };
        }]);
    }

    protected static function metaError(int $code, int $status = 400, ?int $subcode = null): mixed
    {
        return Http::response(['error' => ['code' => $code, 'error_subcode' => $subcode, 'message' => 'Error with '.self::PAGE_TOKEN]], $status);
    }

    /** @param  array<string, mixed>  $payload */
    protected function cms(Site $site, string $call, array $payload = [], ?string $secret = null): TestResponse
    {
        $body = (string) json_encode($payload + ['purpose' => 'instagram-live.'.$call]);
        $signed = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body);

        return $this->call('POST', '/internal/site/v1/instagram-live/'.$call, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    protected function otherSite(): Site
    {
        return $this->site([
            'slug' => 'other', 'name' => 'Other', 'primary_domain' => 'other.example.test',
            'agent_base_url' => 'https://other.example.test', 'agent_secret_encrypted' => 'other-agent-secret-not-real',
        ]);
    }

    /** Opens the link of the site and returns the state Facebook gets. */
    protected function startLogin(Site $site): string
    {
        $url = (string) $this->cms($site, 'connect', ['return' => self::RETURN_URL])->assertOk()->json('url');
        $location = (string) $this->get($url)->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    protected function metaCalls(string $contains = ''): int
    {
        return Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'graph.facebook.com') && ($contains === '' || str_contains($request->url(), $contains)))->count();
    }

    protected function assertNoSecret(string $text): void
    {
        foreach ([self::SECRET, self::PAGE_TOKEN, self::USER_TOKEN, 'EAAusershorttoken'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }
}
