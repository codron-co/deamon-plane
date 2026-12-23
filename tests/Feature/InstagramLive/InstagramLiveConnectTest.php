<?php

namespace Tests\Feature\InstagramLive;

use App\Models\AuditLog;
use App\Models\InstagramLiveConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InstagramLiveConnectTest extends InstagramLiveTestCase
{
    public function test_login_asks_for_the_least_permissions_and_stores_the_chosen_account(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);
        $this->pages = [
            self::page('1', '17841400000000001', 'magaza', 'EAAfirstpage'),
            self::page('2', null),
            self::page('3', '17841400000000003', 'mezat'),
        ];

        $url = (string) $this->cms($site, 'connect', ['return' => self::RETURN_URL])->assertOk()->json('url');
        $location = (string) $this->get($url)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://www.facebook.com/v', $location);
        $this->assertNoSecret($location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('9988776655', $query['client_id']);
        $this->assertSame('instagram_basic,pages_show_list,pages_read_engagement', $query['scope']);
        $this->assertStringEndsWith('/instagram-live/callback', $query['redirect_uri']);

        $this->get('/instagram-live/callback?code=abc&state='.$query['state'])->assertRedirect('/instagram-live/select');
        $page = $this->get('/instagram-live/select')->assertOk()->assertSee('magaza')->assertSee('mezat')->assertSee('Shop');
        $this->assertNoSecret((string) $page->getContent());
        $this->assertStringNotContainsString('EAAfirstpage', (string) $page->getContent());
        $this->assertStringNotContainsString(self::PAGE_TOKEN, serialize(session()->all()));
        $this->assertSame(InstagramLiveConnection::NONE, InstagramLiveConnection::forSite($site)->state);

        $this->post('/instagram-live/select', ['account' => '17841400000000003'])->assertRedirect(self::RETURN_URL.'?canli=connected');

        $connection = InstagramLiveConnection::forSite($site);
        $this->assertSame(['connected', '17841400000000003', 'mezat', '555', self::PAGE_TOKEN], [$connection->state, $connection->ig_user_id, $connection->username, $connection->fb_user_id, $connection->access_token]);
        $this->assertNoSecret((string) $connection->getRawOriginal('access_token'));
        $this->assertNoSecret((string) $connection->toJson());
        $this->assertNoSecret(AuditLog::query()->get()->toJson());
        $this->assertSame(1, AuditLog::query()->where('action', 'instagram_live.connected')->count());

        // The choice is used up.
        $this->post('/instagram-live/select', ['account' => '17841400000000001'])->assertStatus(400);
    }

    public function test_an_account_that_was_not_offered_cannot_be_chosen(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);
        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site));

        $this->post('/instagram-live/select', ['account' => '17841400000000099'])->assertSessionHasErrors('account');

        $this->assertSame(InstagramLiveConnection::NONE, InstagramLiveConnection::forSite($site)->state);
    }

    public function test_forged_missing_expired_or_reused_state_is_refused(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);

        $this->get('/instagram-live/callback?code=abc&state=forged')->assertStatus(400);

        $this->startLogin($site);
        $this->get('/instagram-live/callback?code=abc&state=forged')->assertStatus(400);

        $state = $this->startLogin($site);
        $this->travel(21)->minutes();
        $this->get('/instagram-live/callback?code=abc&state='.$state)->assertStatus(400);
        $this->travelBack();

        $state = $this->startLogin($site);
        $this->get('/instagram-live/callback?code=abc&state='.$state)->assertRedirect('/instagram-live/select');
        $this->get('/instagram-live/callback?code=abc&state='.$state)->assertStatus(400);

        $state = $this->startLogin($site);
        $this->flushSession();
        $this->get('/instagram-live/callback?code=abc&state='.$state)->assertStatus(400);
        $this->get('/instagram-live/select')->assertStatus(400);
    }

    public function test_connect_link_works_once_and_only_returns_to_the_site(): void
    {
        $this->ready();
        $site = $this->site();
        $this->allow($site);

        foreach (['https://evil.example/admin', 'https://shop.example.test@evil.example/', 'javascript:alert(1)', ''] as $return) {
            $this->cms($site, 'connect', ['return' => $return])->assertStatus(422)->assertJsonPath('error', 'invalid');
        }

        $url = (string) $this->cms($site, 'connect', ['return' => self::RETURN_URL])->json('url');
        $this->get($url)->assertRedirect();
        $this->get($url)->assertForbidden();
        $this->get('/instagram-live/connect/'.str_repeat('a', 48))->assertForbidden();

        $url = (string) $this->cms($site, 'connect', ['return' => self::RETURN_URL])->json('url');
        InstagramLiveConnection::forSite($site)->forceFill(['allowed_at' => null])->save();
        $this->get($url)->assertForbidden();
    }

    public function test_denied_login_missing_permission_and_no_account_go_back_with_a_code(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);

        $this->get('/instagram-live/callback?error=access_denied&state='.$this->startLogin($site))->assertRedirect(self::RETURN_URL.'?canli=denied');

        $this->granted = ['instagram_basic', 'pages_show_list'];
        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site))->assertRedirect(self::RETURN_URL.'?canli=error&reason=missing_permission');

        $this->granted[] = 'pages_read_engagement';
        $this->pages = [self::page('2', null)];
        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site))->assertRedirect(self::RETURN_URL.'?canli=error&reason=no_account');
    }

    public function test_falls_back_to_the_user_token_when_meta_refuses_the_page_token(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);
        $this->liveMedia = static fn (Request $request): mixed => $request->hasHeader('Authorization', 'Bearer '.self::PAGE_TOKEN) ? self::metaError(190) : Http::response(['data' => []]);
        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site));
        $this->post('/instagram-live/select', ['account' => '17841400000000001'])->assertRedirect(self::RETURN_URL.'?canli=connected');

        $connection = InstagramLiveConnection::forSite($site);
        $this->assertSame(self::USER_TOKEN, $connection->access_token);
        $this->assertTrue($connection->token_expires_at->isFuture());
    }

    public function test_an_account_whose_live_videos_cannot_be_read_is_not_connected(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->allow($site);
        $this->liveMedia = static fn (): mixed => self::metaError(10, 403);
        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site));

        $this->post('/instagram-live/select', ['account' => '17841400000000001'])->assertRedirect(self::RETURN_URL.'?canli=error&reason=not_readable');
        $this->assertSame(InstagramLiveConnection::NONE, InstagramLiveConnection::forSite($site)->state);
    }

    public function test_a_failing_connection_to_meta_never_logs_the_secret(): void
    {
        $this->ready();
        $site = $this->site();
        $this->allow($site);
        $logged = '';
        Log::listen(static function ($message) use (&$logged): void {
            $logged .= $message->message.json_encode($message->context);
        });
        Http::fake(['https://graph.facebook.com/*' => static fn (Request $request) => throw new ConnectionException('cURL error 28 for '.$request->url())]);

        $this->get('/instagram-live/callback?code=abc&state='.$this->startLogin($site))->assertRedirect(self::RETURN_URL.'?canli=error&reason=meta_unavailable');
        $this->assertNoSecret($logged);
    }

    public function test_the_existing_instagram_login_keeps_its_own_routes(): void
    {
        $this->assertStringEndsWith('/instagram/callback', route('instagram.oauth.callback'));
        $this->assertStringEndsWith('/instagram-live/callback', route('instagram-live.callback'));
    }
}
