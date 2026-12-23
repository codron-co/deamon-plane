<?php

namespace Tests\Feature\InstagramLive;

use App\Models\InstagramLiveConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class InstagramLiveSiteApiTest extends InstagramLiveTestCase
{
    public function test_status_says_not_ready_until_the_app_is_set_and_the_site_is_allowed(): void
    {
        $site = $this->site();
        $this->cms($site, 'status')->assertOk()->assertExactJson(['ok' => true, 'ready' => false, 'reason' => 'not_configured', 'connection' => 'none', 'username' => null]);

        $this->ready();
        $this->cms($site, 'status')->assertJsonPath('ready', false)->assertJsonPath('reason', 'not_allowed');
        $this->cms($site, 'connect', ['return' => self::RETURN_URL])->assertStatus(403)->assertJsonPath('error', 'not_allowed');
        $this->cms($site, 'live')->assertStatus(403)->assertJsonPath('error', 'not_allowed');

        $this->allow($site);
        $this->cms($site, 'status')->assertJsonPath('ready', true)->assertJsonPath('reason', null);
        $this->cms($site, 'live')->assertStatus(409)->assertJsonPath('error', 'not_connected');

        $other = $this->otherSite();
        $this->cms($other, 'status')->assertJsonPath('ready', false);
        $this->ready(open: true);
        $this->cms($other, 'status')->assertJsonPath('ready', true);
    }

    public function test_live_answer_has_id_and_start_and_is_cached_shortly(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->connected($site);
        $this->cms($site, 'live')->assertOk()->assertExactJson(['ok' => true, 'live' => null]);

        $this->liveMedia = ['data' => [['id' => '90010498116233', 'media_type' => 'BROADCAST', 'media_product_type' => 'LIVE', 'timestamp' => '2026-12-23T18:00:00+0000']]];
        $this->cms($site, 'live')->assertJsonPath('live', null);
        $this->assertSame(1, $this->metaCalls('live_media'));

        $this->travel(61)->seconds();
        $answer = $this->cms($site, 'live')->assertOk()->assertExactJson(['ok' => true, 'live' => ['id' => '90010498116233', 'started_at' => '2026-12-23T18:00:00+00:00']]);
        $this->assertNoSecret((string) $answer->getContent());
        $this->assertSame(2, $this->metaCalls('live_media'));

        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.self::PAGE_TOKEN)
            && ! str_contains($request->url(), self::PAGE_TOKEN)
            && str_contains($request->url(), 'appsecret_proof='.hash_hmac('sha256', self::PAGE_TOKEN, self::SECRET)));
    }

    public function test_a_site_only_reaches_its_own_connection(): void
    {
        $this->ready(open: true);
        $this->fakeMeta();
        $site = $this->site();
        $other = $this->otherSite();
        $this->connected($site);

        $this->cms($other, 'status')->assertJsonPath('connection', 'none')->assertJsonPath('username', null);
        $this->cms($other, 'live', ['site' => $site->id, 'site_id' => $site->id])->assertStatus(422);
        $this->cms($other, 'live')->assertStatus(409)->assertJsonPath('error', 'not_connected');
        $this->cms($other, 'disconnect')->assertOk();
        $this->cms($site, 'live', [], (string) $other->agent_secret_encrypted)->assertStatus(401);

        $this->assertSame(InstagramLiveConnection::CONNECTED, InstagramLiveConnection::forSite($site)->state);
        $this->assertSame(0, $this->metaCalls('live_media'));
    }

    public function test_purpose_must_match_the_address(): void
    {
        $this->ready();
        $site = $this->site();
        $this->allow($site);

        $this->cms($site, 'live', ['purpose' => 'instagram-live.status'])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->cms($site, 'status', ['purpose' => 'push.status'])->assertStatus(422);
        $this->postJson('/internal/site/v1/instagram-live/status', ['purpose' => 'instagram-live.status'])->assertStatus(401);
    }

    public function test_a_refused_token_becomes_a_lost_connection_and_is_deleted(): void
    {
        $this->ready();
        $this->fakeMeta();
        foreach ([[190, null], [10, null], [200, null], [100, 33]] as $index => [$code, $subcode]) {
            $site = $this->site(['slug' => 'lost'.$index, 'primary_domain' => 'lost'.$index.'.example.test']);
            $this->connected($site);
            $this->liveMedia = static fn (): mixed => self::metaError($code, 400, $subcode);

            $answer = $this->cms($site, 'live')->assertStatus(409)->assertJsonPath('error', 'connection_lost');
            $this->assertNoSecret((string) $answer->getContent());
            $connection = InstagramLiveConnection::forSite($site);
            $this->assertSame([InstagramLiveConnection::LOST, null], [$connection->state, $connection->access_token]);
            $this->cms($site, 'status')->assertJsonPath('connection', 'lost')->assertJsonPath('username', 'magaza');

            $calls = $this->metaCalls();
            $this->cms($site, 'live')->assertStatus(409)->assertJsonPath('error', 'connection_lost');
            $this->assertSame($calls, $this->metaCalls());
        }
    }

    public function test_meta_trouble_keeps_the_connection_and_waits(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->connected($site);

        $this->liveMedia = static fn (): mixed => self::metaError(2, 500);
        $this->cms($site, 'live')->assertStatus(502)->assertJsonPath('error', 'meta_unavailable');
        $this->cms($site, 'live')->assertStatus(502);
        $this->assertSame(1, $this->metaCalls('live_media'));

        $this->travel(2)->minutes();
        $this->liveMedia = static fn (): mixed => self::metaError(4, 400);
        $this->cms($site, 'live')->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertJsonPath('retry_after', 900);
        // The limit of the whole app: another site does not ask either.
        $other = $this->otherSite();
        $this->connected($other);
        $this->cms($other, 'live')->assertStatus(429);
        $this->assertSame(2, $this->metaCalls('live_media'));
        $this->assertSame(InstagramLiveConnection::CONNECTED, InstagramLiveConnection::forSite($site)->state);
    }

    public function test_a_site_has_its_own_quota(): void
    {
        config(['ops.instagram_live.site_per_minute' => 2]);
        $site = $this->site();
        $this->cms($site, 'status')->assertOk();
        $this->cms($site, 'status')->assertOk();
        $this->cms($site, 'status')->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->cms($this->otherSite(), 'status')->assertOk();
    }

    public function test_disconnect_deletes_the_token_and_revokes_only_an_unshared_login(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $other = $this->otherSite();
        $this->connected($site);
        $this->connected($other, '17841400000000002');

        $this->cms($site, 'disconnect')->assertOk()->assertExactJson(['ok' => true]);
        $connection = InstagramLiveConnection::forSite($site);
        $this->assertSame([InstagramLiveConnection::NONE, null, null, null], [$connection->state, $connection->access_token, $connection->fb_user_id, $connection->username]);
        $this->assertNotNull($connection->allowed_at);
        $this->assertSame(0, $this->metaCalls('/permissions'));

        $this->cms($other, 'disconnect')->assertOk();
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/555/permissions')
            && $request->hasHeader('Authorization', 'Bearer 9988776655|'.self::SECRET));
    }
}
