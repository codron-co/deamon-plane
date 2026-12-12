<?php

namespace Tests\Feature\AutomationMarket;

use App\Models\AuditLog;
use App\Models\AutomationMarketInstall;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketReport;
use App\Models\AutomationMarketSite;
use App\Models\AutomationMarketVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AutomationMarket\Support\MarketTestHelpers;
use Tests\TestCase;

class MarketSiteApiTest extends TestCase
{
    use MarketTestHelpers;
    use RefreshDatabase;

    public function test_a_customer_listing_is_visible_to_other_sites_at_once_as_not_verified(): void
    {
        $owner = $this->marketSite('acme');
        $other = $this->marketSite('beta');

        $created = $this->market('POST', '/listings', $owner, $this->payload())->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.badge', 'community')
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.mine', true)
            ->assertJsonPath('data.trigger', 'catalog.product_price_changed')
            ->assertJsonPath('data.actions', ['core.send_email'])
            ->json('data');

        $list = $this->market('GET', '/listings', $other)->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.per_page', 24)
            ->assertJsonPath('data.items.0.id', $created['id'])
            ->assertJsonPath('data.items.0.mine', false);
        $this->assertSame([
            'id', 'name', 'summary', 'description', 'category', 'badge', 'publisher', 'mine', 'version', 'verified_version',
            'installs', 'trigger', 'actions', 'modules', 'published_at', 'updated_at',
        ], array_keys($list->json('data.items.0')));

        $this->assertTrue(AuditLog::query()->where('action', 'automation_market.published')->where('subject_id', $owner->id)->exists());
    }

    public function test_the_graph_comes_back_byte_for_byte(): void
    {
        $listing = $this->published($this->marketSite('acme'));

        $raw = $this->market('GET', '/listings/'.$listing->id, $this->marketSite('beta'))->assertOk()->getContent();

        $this->assertStringContainsString('"graph":'.json_encode($this->graph(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string) $raw);
        $this->assertStringContainsString('"headers":{}', (string) $raw);
    }

    public function test_no_answer_names_the_publishing_site(): void
    {
        $owner = $this->marketSite('acme');
        $other = $this->marketSite('beta');
        $listing = $this->published($owner);

        foreach (['/listings', '/listings?q=acme-shop', '/listings/'.$listing->id] as $uri) {
            $raw = (string) $this->market('GET', $uri, $other)->assertOk()->getContent();
            foreach ([$owner->id, 'acme-shop', 'Acme Ltd'] as $secret) {
                $this->assertStringNotContainsString($secret, $raw, $uri);
            }
        }
        // Searching for the site itself finds nothing either.
        $this->market('GET', '/listings?q=acme-shop', $other)->assertJsonPath('data.total', 0);
        $this->market('GET', '/listings?q='.$owner->id, $other)->assertJsonPath('data.total', 0);
    }

    public function test_a_request_without_a_valid_signature_is_refused(): void
    {
        $site = $this->marketSite();

        $this->getJson('/internal/site/v1/automation-market/listings')->assertStatus(401);
        $this->market('GET', '/listings', $site, secret: 'wrong')->assertStatus(401);
        $this->market('POST', '/listings', $site, $this->payload(), 'wrong')->assertStatus(401);
        $this->assertSame(0, AutomationMarketListing::query()->count());
    }

    public function test_a_body_over_64_kb_is_refused_before_anything_else(): void
    {
        $site = $this->marketSite();
        $body = (string) json_encode($this->payload(['description' => str_repeat('a', 66000)]));

        $this->market('POST', '/listings', $site, $body)->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'validation_failed');
    }

    public function test_filters_sort_and_page_size(): void
    {
        $owner = $this->marketSite('acme');
        $official = $this->marketSite('codron', official: true);
        $a = $this->published($owner);
        $b = $this->published($owner, ['name' => 'Aylık bülten gönderimi', 'category' => 'sales']);
        $c = $this->published($official, ['name' => 'Hazır karşılama akışı', 'publisher' => 'Deamon']);
        $b->forceFill(['installs' => 7, 'verified_version' => 1])->save();
        $reader = $this->marketSite('beta');
        $ids = fn (string $query): array => array_column($this->market('GET', '/listings?'.$query, $reader)->assertOk()->json('data.items'), 'id');

        $this->assertSame($b->id, $ids('')[0]);
        $this->assertSame([$b->id], $ids('category=sales'));
        $this->assertSame([$c->id], $ids('badge=official'));
        $this->assertSame([$b->id], $ids('badge=verified'));
        $this->assertSame([$a->id], $ids('badge=community'));
        $this->assertSame([$b->id], $ids('q='.urlencode('bülten')));
        $this->assertSame([], $ids('q=_'));
        $this->assertCount(1, $ids('per_page=1&page=2&sort=new'));
        $this->market('GET', '/listings?per_page=500&q=&category=&badge=', $reader)->assertJsonPath('data.per_page', 48);
        $this->market('GET', '/listings?badge=gold', $reader)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->market('GET', '/listings?q[]=x', $reader)->assertStatus(422);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('badFields')]
    public function test_field_problems_are_validation_errors(array $overrides, string $message): void
    {
        $response = $this->market('POST', '/listings', $this->marketSite(), $this->payload($overrides))->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');

        $this->assertStringContainsString($message, implode(' ', $response->json('errors')));
        $this->assertSame(0, AutomationMarketListing::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badFields(): array
    {
        return [
            'short name' => [['name' => 'ab'], 'Ad 3 ile 80'],
            'name in two lines' => [['name' => "Fiyat\ndüşünce"], 'tek satır'],
            'name is a list' => [['name' => ['x']], 'Ad geçersiz'],
            'long summary' => [['summary' => str_repeat('a', 161)], 'Kısa açıklama 10 ile 160'],
            'long description' => [['description' => str_repeat('a ', 1100)], 'Açıklama en çok 2000'],
            'category' => [['category' => 'oyun'], 'Kategori'],
            'module slug' => [['modules' => ['Catalog!']], 'Modül listesi'],
            'cms version' => [['cms_version' => str_repeat('1', 40)], 'CMS sürümü'],
            'graph' => [['graph' => 'x'], 'Akış geçersiz'],
            'our name' => [['publisher' => 'Deamon'], 'Bu yayıncı adı kullanılamaz'],
            'our name with look-alikes' => [['publisher' => 'Dеаmоn Resmî'], 'Bu yayıncı adı kullanılamaz'],
        ];
    }

    public function test_unsafe_content_is_refused_for_everyone_with_turkish_reasons(): void
    {
        $official = $this->marketSite('codron', official: true);

        $response = $this->market('POST', '/listings', $official, $this->payload(['graph' => $this->graph('Yazın: satis@ornek.com')]))
            ->assertStatus(422)
            ->assertJsonPath('error', 'unsafe_content');

        $this->assertStringContainsString('3. adım', implode(' ', $response->json('errors')));
        $this->assertStringContainsString('e-posta', implode(' ', $response->json('errors')));
        $this->assertStringNotContainsString('satis@ornek.com', (string) $response->getContent());
    }

    public function test_the_same_publish_twice_is_one_listing(): void
    {
        $site = $this->marketSite();
        $first = $this->market('POST', '/listings', $site, $this->payload())->assertStatus(201)->json('data.id');

        $this->market('POST', '/listings', $site, $this->payload())->assertOk()->assertJsonPath('data.id', $first);

        $this->assertSame(1, AutomationMarketListing::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'automation_market.published')->count());
    }

    public function test_an_update_drops_the_verified_badge_and_keeps_every_version(): void
    {
        $site = $this->marketSite();
        $listing = $this->published($site);
        $listing->forceFill(['verified_version' => 1])->save();
        $reader = $this->marketSite('beta');
        $this->market('GET', '/listings/'.$listing->id, $reader)->assertJsonPath('data.badge', 'verified');

        // Identical content is not a new version.
        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload())->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.badge', 'verified');

        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['graph' => $this->graph('Yeni konu')]))->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.verified_version', 1)
            ->assertJsonPath('data.badge', 'community');

        $this->assertSame([1, 2], AutomationMarketVersion::query()->orderBy('version')->pluck('version')->all());
        $this->assertStringContainsString('Yeni konu', (string) $this->market('GET', '/listings/'.$listing->id, $reader)->getContent());
    }

    public function test_an_official_site_keeps_its_badge_through_updates(): void
    {
        $site = $this->marketSite('codron', official: true);
        $listing = $this->published($site, ['publisher' => 'Deamon']);

        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['publisher' => 'Deamon', 'name' => 'Yeni adıyla akış']))
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.badge', 'official');
    }

    public function test_the_owner_sees_hidden_and_withdrawn_listings_and_nobody_else_does(): void
    {
        $owner = $this->marketSite('acme');
        $other = $this->marketSite('beta');
        $hidden = $this->published($owner);
        $hidden->forceFill(['hidden_at' => now(), 'hidden_reason' => 'Yanıltıcı metin'])->save();
        $withdrawn = $this->published($owner, ['name' => 'İkinci akış', 'graph' => $this->graph('İkinci konu')]);
        $this->market('POST', '/listings/'.$withdrawn->id.'/withdraw', $owner)->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->market('POST', '/listings/'.$withdrawn->id.'/withdraw', $owner)->assertOk();

        foreach ([$hidden, $withdrawn] as $listing) {
            $this->market('GET', '/listings/'.$listing->id, $owner)->assertOk();
            $this->market('GET', '/listings/'.$listing->id, $other)->assertStatus(404)->assertJsonPath('error', 'not_found');
            $this->market('POST', '/listings/'.$listing->id.'/installed', $other, ['version' => 1])->assertStatus(404);
            $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'spam'])->assertStatus(404);
        }
        $this->market('GET', '/listings', $other)->assertJsonPath('data.total', 0);

        $mine = collect($this->market('GET', '/mine', $owner)->assertOk()->json('data.items'))->keyBy('id');
        $this->assertSame('hidden', $mine[$hidden->id]['status']);
        $this->assertSame('Yanıltıcı metin', $mine[$hidden->id]['hidden_reason']);
        $this->assertSame('withdrawn', $mine[$withdrawn->id]['status']);
        $this->assertNull($mine[$withdrawn->id]['hidden_reason']);
        $this->market('GET', '/mine', $other)->assertJsonPath('data.items', []);
        $this->assertSame(1, AuditLog::query()->where('action', 'automation_market.withdrawn')->count());
    }

    public function test_a_hidden_flow_does_not_come_back_under_another_name(): void
    {
        $site = $this->marketSite('acme');
        $listing = $this->published($site);
        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['graph' => $this->graph('Yeni konu')]))->assertOk()->assertJsonPath('data.version', 2);
        $other = $this->published($site, ['name' => 'Başka akış', 'graph' => $this->graph('Başka konu')]);
        $listing->refresh()->forceFill(['hidden_at' => now(), 'hidden_reason' => 'Yanıltıcı'])->save();

        $moved = $this->graph();
        $moved['nodes'][0]['position'] = ['x' => 900, 'y' => -40];
        $moved['nodes'][2]['label'] = 'Bambaşka bir ad';
        $moved['nodes'][0]['id'] = 'basla';
        $moved['edges'][0]['from'] = 'basla';
        $moved['nodes'] = array_reverse($moved['nodes']);
        unset($moved['nodes'][0]['input']['headers']);

        // The first version, the last one, and the first one rearranged.
        foreach ([$this->graph(), $this->graph('Yeni konu'), $moved] as $graph) {
            $payload = $this->payload(['name' => 'Bambaşka ad', 'summary' => 'Bambaşka bir kısa açıklama.', 'graph' => $graph]);
            $this->market('POST', '/listings', $site, $payload)->assertStatus(403)->assertJsonPath('error', 'forbidden');
            $this->market('PUT', '/listings/'.$other->id, $site, $payload)->assertStatus(403);
        }
        $this->assertSame(1, $other->refresh()->version);

        // Withdrawing the hidden listing does not clear the way, another site is not affected.
        $this->market('POST', '/listings/'.$listing->id.'/withdraw', $site)->assertOk();
        $this->market('POST', '/listings', $site, $this->payload())->assertStatus(403);
        $this->market('POST', '/listings', $this->marketSite('beta'), $this->payload())->assertStatus(201);
    }

    public function test_only_official_sites_may_claim_trust(): void
    {
        $site = $this->marketSite('acme');
        foreach ([['name' => 'Doğrulanmış'], ['name' => '✔ Sipariş takibi'], ['summary' => 'Deamon onaylı fiyat takibi.'], ['description' => 'Deamon ekibi tarafından onaylandı.']] as $claim) {
            $this->market('POST', '/listings', $site, $this->payload($claim))->assertStatus(422)->assertJsonPath('error', 'unsafe_content');
        }
        foreach (['Onaylı Mağaza', 'Dearnon', 'Acme ✅'] as $publisher) {
            $this->market('POST', '/listings', $site, $this->payload(['publisher' => $publisher]))->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        }
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Sipariş onaylanınca haber ver', 'publisher' => 'Damon']))->assertStatus(201);
        $this->market('POST', '/listings', $this->marketSite('codron', official: true), $this->payload(['name' => 'Resmî fiyat otomasyonu', 'publisher' => 'Deamon']))->assertStatus(201);
    }

    public function test_the_own_list_stops_at_200_and_keeps_live_listings(): void
    {
        $site = $this->marketSite('acme');
        $live = $this->published($site);
        $live->forceFill(['version_published_at' => now()->subYear()])->save();
        foreach (range(1, 205) as $index) {
            $copy = $live->replicate();
            $copy->forceFill(['withdrawn_at' => now(), 'version_published_at' => now(), 'name' => 'Eski '.$index])->save();
        }

        $items = $this->market('GET', '/mine', $site)->assertOk()->json('data.items');
        $this->assertCount(200, $items);
        $this->assertSame($live->id, $items[0]['id']);
    }

    public function test_updating_republishes_a_withdrawn_listing_but_never_shows_a_hidden_one(): void
    {
        $site = $this->marketSite();
        $listing = $this->published($site);
        $this->market('POST', '/listings/'.$listing->id.'/withdraw', $site)->assertOk();
        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload())->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 1);

        $listing->refresh()->forceFill(['hidden_at' => now(), 'hidden_reason' => 'Neden'])->save();
        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['name' => 'Başka bir ad']))->assertOk()->assertJsonPath('data.status', 'hidden');
        // Sending the hidden flow again as a new listing is not a way around it.
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Başka bir ad']))->assertStatus(403)->assertJsonPath('error', 'forbidden');
    }

    public function test_another_sites_listing_cannot_be_changed(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $other = $this->marketSite('beta');

        $this->market('PUT', '/listings/'.$listing->id, $other, $this->payload(['name' => 'Ele geçirildi']))->assertStatus(404)->assertJsonPath('error', 'not_found');
        $this->market('POST', '/listings/'.$listing->id.'/withdraw', $other)->assertStatus(404);
        $this->market('GET', '/listings/yok', $other)->assertStatus(404)->assertJsonPath('error', 'not_found');
        $this->assertSame('Fiyat düşünce haber ver', $listing->refresh()->name);
        $this->assertNull($listing->withdrawn_at);
    }

    public function test_a_blocked_site_cannot_publish_or_update_but_can_still_browse_and_withdraw(): void
    {
        $site = $this->marketSite();
        $listing = $this->published($site);
        AutomationMarketSite::query()->whereKey($site->id)->update(['publish_blocked_at' => now()]);

        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Yeni akış']))->assertStatus(403)->assertJsonPath('error', 'forbidden');
        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['name' => 'Yeni akış']))->assertStatus(403);
        $this->market('GET', '/listings', $site)->assertOk();
        $this->market('POST', '/listings/'.$listing->id.'/withdraw', $site)->assertOk();
    }

    public function test_at_most_fifty_listings_per_site(): void
    {
        $site = $this->marketSite();
        $first = $this->published($site);
        for ($i = 2; $i <= 50; $i++) {
            $first->replicate()->forceFill(['name' => 'Akış '.$i])->save();
        }

        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Elli birinci']))->assertStatus(409)->assertJsonPath('error', 'limit_reached');

        // Withdrawing one makes room; bringing it back needs room again.
        $this->market('POST', '/listings/'.$first->id.'/withdraw', $site)->assertOk();
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Elli birinci']))->assertStatus(201);
        $this->market('PUT', '/listings/'.$first->id, $site, $this->payload())->assertStatus(409)->assertJsonPath('error', 'limit_reached');
    }

    public function test_at_most_ten_publishes_and_updates_a_day(): void
    {
        $site = $this->marketSite();
        $listing = $this->published($site);
        for ($i = 2; $i <= 10; $i++) {
            $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['name' => 'Akış adı '.$i]))->assertOk();
        }

        $this->market('PUT', '/listings/'.$listing->id, $site, $this->payload(['name' => 'On birinci']))->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'On ikinci']))->assertStatus(429);
        $this->assertSame(10, $listing->refresh()->version);

        $this->travel(25)->hours();
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Ertesi gün']))->assertStatus(201);
    }

    public function test_an_install_is_counted_once_per_site(): void
    {
        $owner = $this->marketSite('acme');
        $listing = $this->published($owner);
        $other = $this->marketSite('beta');

        $this->market('POST', '/listings/'.$listing->id.'/installed', $other, ['version' => 1])->assertOk()->assertJsonPath('data.installs', 1);
        $this->market('POST', '/listings/'.$listing->id.'/installed', $other, ['version' => 1])->assertOk()->assertJsonPath('data.installs', 1);
        $this->market('POST', '/listings/'.$listing->id.'/installed', $owner, ['version' => 1])->assertOk()->assertJsonPath('data.installs', 1);
        $this->market('POST', '/listings/'.$listing->id.'/installed', $this->marketSite('gama'), ['version' => 1])->assertJsonPath('data.installs', 2);
        $this->market('POST', '/listings/'.$listing->id.'/installed', $other, ['version' => 9])->assertStatus(422);
        $this->market('POST', '/listings/'.$listing->id.'/installed', $other, [])->assertStatus(422);

        $this->assertSame(2, AutomationMarketInstall::query()->count());
    }

    public function test_one_open_report_per_site_and_listing(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $other = $this->marketSite('beta');

        $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'harmful', 'note' => 'Garip adres'])->assertOk()->assertJsonPath('data.reported', true);
        $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'spam', 'note' => 'Yine'])->assertOk();
        $report = AutomationMarketReport::query()->sole();
        $this->assertSame('harmful', $report->reason);
        $this->assertSame(1, $report->version);

        $report->forceFill(['closed_at' => now(), 'open_key' => null])->save();
        $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'spam'])->assertOk();
        $this->assertSame(2, AutomationMarketReport::query()->count());

        $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'kotu'])->assertStatus(422);
        $this->market('POST', '/listings/'.$listing->id.'/report', $other, ['reason' => 'spam', 'note' => str_repeat('a', 501)])->assertStatus(422);
    }

    public function test_the_per_site_rate_limit_answers_in_the_market_envelope(): void
    {
        $site = $this->marketSite();
        for ($i = 0; $i < 60; $i++) {
            $this->market('GET', '/mine', $site)->assertOk();
        }

        $this->market('GET', '/mine', $site)->assertStatus(429)->assertJsonPath('ok', false)->assertJsonPath('error', 'rate_limited');
        $this->market('GET', '/mine', $this->marketSite('beta'))->assertOk();
    }

    public function test_deleting_the_site_for_good_keeps_checked_listings_and_withdraws_the_rest(): void
    {
        $site = $this->marketSite();
        $checked = $this->published($site);
        $checked->forceFill(['verified_version' => 1])->save();
        $unchecked = $this->published($site, ['name' => 'Doğrulanmamış akış']);
        $reader = $this->marketSite('beta');

        $site->delete();
        $this->market('GET', '/listings', $reader)->assertJsonPath('data.total', 2);

        $site->forceDelete();
        $this->market('GET', '/listings', $reader)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $checked->id)
            ->assertJsonPath('data.items.0.badge', 'verified')
            ->assertJsonPath('data.items.0.mine', false);
        $this->assertNull($checked->refresh()->site_id);
        $this->assertSame('withdrawn', $unchecked->refresh()->status());
    }

    public function test_the_migration_can_be_rolled_back(): void
    {
        $path = 'database/migrations/2026_12_12_120000_create_automation_market_tables.php';
        $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();
        $this->assertFalse(\Schema::hasTable('automation_market_listings'));
        $this->artisan('migrate', ['--path' => $path])->assertSuccessful();
        $this->assertTrue(\Schema::hasTable('automation_market_reports'));
    }
}
