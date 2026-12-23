<?php

namespace Tests\Feature\InstagramLive;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\InstagramDeletionRequest;
use App\Models\InstagramLiveConnection;
use App\Models\InstagramLiveSetting;

class InstagramLiveOpsTest extends InstagramLiveTestCase
{
    public function test_only_a_super_admin_saves_the_app_and_allows_sites(): void
    {
        $site = $this->site();
        $this->actingAs($this->user(OpsRole::Operator));
        $this->put(route('ops.instagram-live.update'), ['app_id' => '1', 'app_secret' => 'x'])->assertForbidden();
        $this->post(route('ops.instagram-live.sites'), ['site' => $site->id, 'allowed' => 1])->assertForbidden();

        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->put(route('ops.instagram-live.update'), ['app_id' => '9988776655', 'app_secret' => self::SECRET, 'open_to_all' => 0])->assertSessionHasNoErrors();
        $settings = InstagramLiveSetting::current();
        $this->assertTrue($settings->isReady());
        $this->assertNoSecret((string) $settings->getRawOriginal('app_secret'));

        $this->put(route('ops.instagram-live.update'), ['app_id' => '9988776655', 'app_secret' => '', 'open_to_all' => 1]);
        $this->assertSame([self::SECRET, true], [InstagramLiveSetting::current()->app_secret, InstagramLiveSetting::current()->open_to_all]);

        $this->post(route('ops.instagram-live.sites'), ['site' => 'shop', 'allowed' => 1])->assertSessionHas('status');
        $this->assertNotNull(InstagramLiveConnection::forSite($site)->allowed_at);

        $page = $this->get(route('ops.instagram-live.edit'))->assertOk()->assertSee('Shop')->assertSee('/instagram-live/callback')->assertSee('/webhooks/instagram-live/deauthorize');
        $this->assertNoSecret((string) $page->getContent());
        $this->assertNoSecret((string) $this->getJson(route('ops.instagram-live.edit'))->assertOk()->assertJsonPath('sites.0.slug', 'shop')->getContent());
        $this->assertNoSecret(AuditLog::query()->get()->toJson());
    }

    public function test_taking_the_permission_back_disconnects_the_site(): void
    {
        $this->ready();
        $this->fakeMeta();
        $site = $this->site();
        $this->connected($site);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->post(route('ops.instagram-live.sites'), ['site' => $site->id, 'allowed' => 0])->assertSessionHas('status');

        $connection = InstagramLiveConnection::forSite($site);
        $this->assertSame([null, null, InstagramLiveConnection::NONE], [$connection->allowed_at, $connection->access_token, $connection->state]);
    }

    public function test_mcp_reads_the_state_without_a_secret(): void
    {
        $this->ready();
        $this->fakeMeta();
        $this->connected($this->site());

        $result = $this->mcp($this->user(OpsRole::SuperAdmin), 'get_instagram_live');
        $this->assertStringContainsString('magaza', (string) json_encode($result));
        $this->assertNoSecret((string) json_encode($result));

        $this->mcp($this->user(OpsRole::SuperAdmin), 'set_instagram_live_site', ['site' => 'shop', 'allowed' => false]);
        $this->assertSame(0, InstagramLiveConnection::query()->whereNotNull('allowed_at')->count());
    }

    public function test_meta_callbacks_delete_the_token_of_that_person_only(): void
    {
        $this->ready();
        $site = $this->site();
        $other = $this->otherSite();
        $this->connected($site);
        $this->connected($other, '17841400000000002', '777');

        $this->post('/webhooks/instagram-live/deauthorize', ['signed_request' => $this->signed('555', 'wrong')])->assertStatus(400);
        $this->post('/webhooks/instagram-live/deauthorize', [])->assertStatus(400);
        $this->assertSame(InstagramLiveConnection::CONNECTED, InstagramLiveConnection::forSite($site)->state);

        $this->post('/webhooks/instagram-live/deauthorize', ['signed_request' => $this->signed('555')])->assertOk();
        $connection = InstagramLiveConnection::forSite($site);
        $this->assertSame([InstagramLiveConnection::LOST, null, null, null, null], [$connection->state, $connection->access_token, $connection->fb_user_id, $connection->ig_user_id, $connection->username]);
        $this->assertSame(InstagramLiveConnection::CONNECTED, InstagramLiveConnection::forSite($other)->state);

        $answer = $this->post('/webhooks/instagram-live/data-deletion', ['signed_request' => $this->signed('777')])->assertOk();
        $request = InstagramDeletionRequest::query()->where('type', 'deletion')->sole();
        $answer->assertExactJson(['url' => $request->statusUrl(), 'confirmation_code' => $request->confirmation_code]);
        $this->assertSame([InstagramDeletionRequest::STATUS_COMPLETED, [$other->id]], [$request->status, $request->site_ids]);
        $this->assertNull(InstagramLiveConnection::forSite($other)->access_token);
        $this->get($request->statusUrl())->assertOk();
    }

    private function signed(string $userId, string $secret = self::SECRET): string
    {
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $payload = $encode((string) json_encode(['algorithm' => 'HMAC-SHA256', 'user_id' => $userId, 'issued_at' => time()]));

        return $encode(hash_hmac('sha256', $payload, $secret, true)).'.'.$payload;
    }
}
