<?php

namespace Tests\Feature\AutomationMarket;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\AutomationMarketReport;
use App\Models\AutomationMarketSite;
use App\Models\McpToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\Feature\AutomationMarket\Support\MarketTestHelpers;
use Tests\TestCase;

class MarketOpsTest extends TestCase
{
    use MarketTestHelpers;
    use RefreshDatabase;

    public function test_the_list_filters_and_answers_with_the_region_only(): void
    {
        $owner = $this->marketSite('acme');
        $one = $this->published($owner);
        $two = $this->published($owner, ['name' => 'Aylık bülten gönderimi']);
        $two->forceFill(['verified_version' => 1])->save();
        $this->actingAs($this->opsUser(OpsRole::Viewer));

        $this->get(route('ops.automation-market.index'))->assertOk()
            ->assertSee('Otomasyon Pazarı')->assertSee($one->name)->assertSee($two->name)->assertSee('Acme Ltd')
            ->assertSee('data-ops-list-region', false);
        $this->get(route('ops.automation-market.index', ['badge' => 'verified']))->assertOk()->assertSee($two->name)->assertDontSee($one->name);
        $this->get(route('ops.automation-market.index', ['q' => 'acme-shop']))->assertSee($one->name);
        $this->get(route('ops.automation-market.index', ['status' => 'hidden']))->assertSee('Aramaya uyan otomasyon yok');
        $this->get(route('ops.automation-market.index', ['q' => 'bülten']), ['X-Ops-List-Fragment' => 'region'])->assertOk()
            ->assertSee($two->name)->assertDontSee('<html', false);
    }

    public function test_the_detail_shows_every_text_and_where_data_goes(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $this->actingAs($this->opsUser(OpsRole::Viewer));

        $this->get(route('ops.automation-market.show', $listing))->assertOk()
            ->assertSee('Ürün fiyatı değişti')
            ->assertSee('E-posta gönder (e-posta gider)')
            ->assertSee('trigger.change_percent')
            ->assertSee('trigger.old_price')
            ->assertSee('{{ trigger.product_name }} şimdi %{{ trigger.discount_percent }} indirimde')
            ->assertSee('Eski fiyat {{ trigger.old_price }}')
            ->assertSee('Acme Ltd')
            ->assertDontSee(route('ops.automation-market.verify', $listing), false);
    }

    public function test_customer_text_is_escaped_everywhere(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $bad = '<script>alert(1)</script>';
        // The checker would refuse this; the page must be safe without it.
        $listing->forceFill(['name' => $bad, 'summary' => $bad, 'publisher' => $bad, 'hidden_at' => now(), 'hidden_reason' => $bad])->save();
        $graph = $this->graph($bad);
        $graph['nodes'][2]['label'] = $bad;
        $graph['nodes'][2]['key'] = 'x.y"><script>alert(1)</script>';
        $listing->currentVersion()?->forceFill(['name' => $bad, 'summary' => $bad, 'description' => $bad, 'publisher' => $bad, 'graph' => json_encode($graph)])->save();
        AutomationMarketReport::query()->create(['listing_id' => $listing->id, 'site_id' => $listing->site_id, 'version' => 1, 'reason' => 'spam', 'note' => $bad, 'open_key' => 'x']);
        AutomationMarketSite::query()->where('site_id', $listing->site_id)->update(['publish_blocked_at' => now(), 'publish_block_reason' => '"><script>alert(1)</script>']);
        $this->actingAs($this->opsUser(OpsRole::SuperAdmin));

        foreach (['index' => [], 'show' => [$listing], 'publishers' => []] as $page => $params) {
            $this->get(route('ops.automation-market.'.$page, $params))->assertOk()->assertDontSee('<script>alert(1)', false);
        }
    }

    public function test_an_operator_verifies_the_version_it_saw(): void
    {
        $owner = $this->marketSite('acme');
        $listing = $this->published($owner);
        $user = $this->opsUser();
        $this->actingAs($user);

        // The publisher updates while the operator reads version 1.
        $this->market('PUT', '/listings/'.$listing->id, $owner, $this->payload(['name' => 'Değişen akış']))->assertOk();
        $this->post(route('ops.automation-market.verify', $listing), ['version' => 1])->assertSessionHas('error');
        $this->assertNull($listing->refresh()->verified_version);

        $this->post(route('ops.automation-market.verify', $listing), [])->assertSessionHasErrors('version');
        $this->post(route('ops.automation-market.verify', $listing), ['version' => 2])->assertSessionHas('status');
        $this->assertSame('verified', $listing->refresh()->badge());
        $this->assertSame($user->id, $listing->verified_by);
        $this->assertTrue(AuditLog::query()->where('action', 'automation_market.verified')->where('actor_user_id', $user->id)->where('subject_id', $listing->id)->exists());

        $this->post(route('ops.automation-market.unverify', $listing))->assertSessionHas('status');
        $this->assertSame('community', $listing->refresh()->badge());
    }

    public function test_hiding_needs_a_reason_and_showing_again_needs_the_current_version(): void
    {
        $owner = $this->marketSite('acme');
        $listing = $this->published($owner);
        $this->actingAs($this->opsUser());

        $this->post(route('ops.automation-market.hide', $listing), ['reason' => ' '])->assertSessionHasErrors('reason');
        $this->post(route('ops.automation-market.hide', $listing), ['reason' => 'Yanıltıcı açıklama'])->assertSessionHas('status');
        $this->assertSame('hidden', $listing->refresh()->status());
        $this->get(route('ops.automation-market.show', $listing))->assertSee('Yanıltıcı açıklama');

        $this->market('PUT', '/listings/'.$listing->id, $owner, $this->payload(['name' => 'Düzeltilmiş akış']))->assertOk();
        $this->post(route('ops.automation-market.unhide', $listing), ['version' => 1])->assertSessionHas('error');
        $this->post(route('ops.automation-market.unhide', $listing), ['version' => 2])->assertSessionHas('status');
        $this->assertSame('published', $listing->refresh()->status());
        $this->assertNull($listing->hidden_reason);
    }

    public function test_a_viewer_reads_and_changes_nothing(): void
    {
        $site = $this->marketSite('acme');
        $listing = $this->published($site);
        $report = AutomationMarketReport::query()->create(['listing_id' => $listing->id, 'site_id' => $site->id, 'version' => 1, 'reason' => 'spam', 'open_key' => 'x']);
        $this->actingAs($this->opsUser(OpsRole::Viewer));

        foreach ([
            route('ops.automation-market.verify', $listing) => ['version' => 1],
            route('ops.automation-market.unverify', $listing) => [],
            route('ops.automation-market.hide', $listing) => ['reason' => 'Neden neden'],
            route('ops.automation-market.unhide', $listing) => ['version' => 1],
            route('ops.automation-market.reports.close', [$listing, $report->id]) => [],
            route('ops.automation-market.publishers.block', $site) => ['reason' => 'Neden neden'],
            route('ops.automation-market.publishers.unblock', $site) => [],
            route('ops.automation-market.publishers.official', $site) => ['official' => 1],
        ] as $url => $body) {
            $this->post($url, $body)->assertForbidden();
        }
        $this->get(route('ops.automation-market.publishers'))->assertOk();
    }

    public function test_only_a_super_admin_makes_a_site_official(): void
    {
        $site = $this->marketSite('acme');
        $listing = $this->published($site);
        $this->actingAs($this->opsUser());
        $this->post(route('ops.automation-market.publishers.official', $site), ['official' => 1])->assertForbidden();

        $this->actingAs($this->opsUser(OpsRole::SuperAdmin));
        $this->post(route('ops.automation-market.publishers.official', $site), ['official' => 1])->assertSessionHas('status');
        $this->assertSame('official', $listing->fresh()?->badge());
        $this->assertTrue(AuditLog::query()->where('action', 'automation_market.official_changed')->where('subject_id', $site->id)->exists());
    }

    public function test_losing_the_official_flag_takes_the_badge_the_check_and_our_name(): void
    {
        $site = $this->marketSite('codron', official: true);
        $ours = $this->published($site, ['publisher' => 'Deamon']);
        $other = $this->published($site, ['name' => 'Kendi adıyla akış', 'publisher' => 'Vitrin Ekibi']);
        $other->forceFill(['verified_version' => 1])->save();
        $this->actingAs($this->opsUser(OpsRole::SuperAdmin));

        $this->post(route('ops.automation-market.publishers.official', $site), ['official' => 0])->assertSessionHas('status');

        $this->assertSame('hidden', $ours->refresh()->status());
        $this->assertSame('published', $other->refresh()->status());
        $this->assertSame('community', $other->badge());
        $this->assertNull($other->verified_version);
    }

    public function test_blocking_a_site_can_hide_what_it_published(): void
    {
        $site = $this->marketSite('acme');
        $listing = $this->published($site);
        $this->actingAs($this->opsUser());

        $this->post(route('ops.automation-market.publishers.block', $site), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('ops.automation-market.publishers.block', $site), ['reason' => 'Yanıltıcı yayınlar'])->assertSessionHas('status');
        $this->assertSame('published', $listing->refresh()->status());
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Yeni akış']))->assertStatus(403);
        $this->get(route('ops.automation-market.publishers', ['show' => 'blocked']))->assertSee('Acme Ltd')->assertSee('Yayın yapamaz');

        $this->post(route('ops.automation-market.publishers.block', $site), ['reason' => 'Yanıltıcı yayınlar', 'hide_listings' => 1]);
        $this->assertSame('hidden', $listing->refresh()->status());

        $this->post(route('ops.automation-market.publishers.unblock', $site))->assertSessionHas('status');
        $this->assertSame('hidden', $listing->refresh()->status());
        $this->market('POST', '/listings', $site, $this->payload(['name' => 'Yeni akış', 'graph' => $this->graph('Yeni konu')]))->assertStatus(201);
    }

    public function test_a_hidden_or_withdrawn_listing_is_not_verified(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $this->actingAs($this->opsUser());
        foreach (['hidden_at', 'withdrawn_at'] as $column) {
            $listing->forceFill(['hidden_at' => null, 'withdrawn_at' => null, $column => now()])->save();

            $this->get(route('ops.automation-market.show', $listing))->assertOk()->assertDontSee(route('ops.automation-market.verify', $listing));
            $this->post(route('ops.automation-market.verify', $listing), ['version' => 1])
                ->assertSessionHas('error', 'Gizli ya da yayından kaldırılmış otomasyon doğrulanamaz.');
            $this->assertNotSame('verified', $listing->refresh()->badge());
        }
        $this->assertSame(0, AuditLog::query()->where('action', 'automation_market.verified')->count());
    }

    public function test_the_operator_sees_what_a_visitor_decides(): void
    {
        $graph = $this->graph('Merhaba {{ trigger.fields.name }}');
        $graph['nodes'][0]['key'] = 'forms.submitted';
        $graph['nodes'][2]['input']['to'] = '{{ trigger.email }}';
        $listing = $this->published($this->marketSite('acme'), ['graph' => $graph]);
        $plain = $this->published($this->marketSite('beta'));
        $this->actingAs($this->opsUser());

        $this->get(route('ops.automation-market.show', $listing))->assertOk()->assertSee('Alıcıyı formu dolduran kişi belirler')->assertDontSee('Değeri ziyaretçi belirler');
        $this->get(route('ops.automation-market.show', $plain))->assertOk()->assertDontSee('formu dolduran kişi');

        // Refused today, but a flow stored before the rule must still warn.
        $graph['nodes'][2]['input'] = ['order_id' => '{{ trigger.fields.no }}'];
        $listing->currentVersion()?->forceFill(['graph' => json_encode($graph)])->save();
        $this->get(route('ops.automation-market.show', $listing))->assertOk()->assertSee('Değeri ziyaretçi belirler');
    }

    public function test_a_damaged_graph_does_not_break_the_page(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        $this->actingAs($this->opsUser());
        $node = ['id' => 'c1', 'type' => 'condition'];
        foreach ([
            ['nodes' => [$node + ['key' => ['x' => 'y'], 'label' => ['a'], 'match' => ['b'], 'rules' => [['field' => ['x'], 'op' => ['y'], 'value' => ['a' => ['b' => null]]], 'x']]], 'edges' => [['from' => 'c1', 'to' => 'yok'], 'x']],
            ['nodes' => [$node + ['rules' => 'x'], 'x', ['id' => ['a']]], 'edges' => 'x'],
            ['nodes' => [['id' => 's1', 'type' => 'schedule', 'schedule' => ['cron' => ['x'], 'every' => ['y'], 'day' => [1]]], ['id' => 'w1', 'type' => 'wait', 'duration' => 'x'], ['id' => 'f1', 'type' => 'foreach', 'items' => [['a' => 1]], 'limit' => []], ['id' => 'a1', 'type' => 'action', 'key' => 5, 'input' => 'x'], ['id' => 'z1', 'type' => 'yok']], 'edges' => [['from' => 's1', 'to' => 'w1'], ['from' => 'w1', 'to' => 's1', 'branch' => ['x']]]],
            ['nodes' => 'x'], [],
        ] as $index => $graph) {
            $listing->currentVersion()?->forceFill(['graph' => json_encode((object) $graph)])->save();
            $this->get(route('ops.automation-market.show', $listing))->assertOk();
            $this->getJson(route('ops.automation-market.show', $listing))->assertOk();
            if ($index !== 2) {
                $this->get(route('ops.automation-market.show', $listing))->assertSee('Akışın bir bölümü okunamadı');
            }
        }
    }

    public function test_a_report_is_closed_once_and_only_under_its_own_listing(): void
    {
        $site = $this->marketSite('acme');
        $listing = $this->published($site);
        $elsewhere = $this->published($site, ['name' => 'Başka akış']);
        $this->market('POST', '/listings/'.$listing->id.'/report', $this->marketSite('beta'), ['reason' => 'broken', 'note' => 'Göndermiyor'])->assertOk();
        $report = AutomationMarketReport::query()->sole();
        $this->actingAs($this->opsUser());

        $this->get(route('ops.automation-market.index', ['reports' => 'open']))->assertSee($listing->name)->assertDontSee($elsewhere->name);
        $this->get(route('ops.automation-market.show', $listing))->assertSee('Göndermiyor')->assertSee('Beta Ltd');
        $this->post(route('ops.automation-market.reports.close', [$elsewhere, $report->id]))->assertNotFound();
        $this->post(route('ops.automation-market.reports.close', [$listing, $report->id]))->assertSessionHas('status');
        $this->post(route('ops.automation-market.reports.close', [$listing, $report->id]));

        $this->assertNotNull($report->refresh()->closed_at);
        $this->assertNull($report->open_key);
        $this->assertSame(1, AuditLog::query()->where('action', 'automation_market.report_closed')->count());
    }

    public function test_an_old_version_can_be_read_but_not_verified(): void
    {
        $owner = $this->marketSite('acme');
        $listing = $this->published($owner);
        $this->market('PUT', '/listings/'.$listing->id, $owner, $this->payload(['graph' => $this->graph('İkinci konu')]))->assertOk();
        $this->actingAs($this->opsUser());

        $this->get(route('ops.automation-market.show', ['listing' => $listing, 'version' => 1]))->assertOk()
            ->assertSee('Eski sürüme bakıyorsunuz')->assertDontSee('İkinci konu')->assertDontSee(route('ops.automation-market.verify', $listing), false);
        $this->get(route('ops.automation-market.show', ['listing' => $listing, 'version' => 9]))->assertNotFound();
        $this->get(route('ops.automation-market.show', ['listing' => Str::ulid()]))->assertNotFound();
    }

    public function test_mcp_tools_read_and_review(): void
    {
        $listing = $this->published($this->marketSite('acme'));
        [, $plain] = McpToken::issue($this->opsUser(), 'agent', ['read', 'write']);
        $call = fn (string $tool, array $arguments): array => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments === [] ? (object) [] : $arguments],
        ], ['Authorization' => 'Bearer '.$plain])->assertOk()->json('result');

        $list = $call('list_automation_market', ['badge' => 'community'])['structuredContent'];
        $this->assertStringContainsString($listing->id, (string) json_encode($list));

        $detail = $call('get_automation_market_listing', ['listing' => $listing->id]);
        $this->assertFalse($detail['isError'], (string) json_encode($detail));
        $this->assertStringContainsString('trigger.old_price', (string) json_encode($detail['structuredContent']));

        $this->assertTrue($call('verify_automation_market_listing', ['listing' => $listing->id, 'version' => 7])['isError']);
        $this->assertFalse($call('verify_automation_market_listing', ['listing' => $listing->id, 'version' => 1])['isError']);
        $this->assertSame('verified', $listing->refresh()->badge());
        $this->assertFalse($call('unverify_automation_market_listing', ['listing' => $listing->id])['isError']);
        $this->assertTrue($call('hide_automation_market_listing', ['listing' => $listing->id])['isError']);
        $this->assertFalse($call('hide_automation_market_listing', ['listing' => $listing->id, 'reason' => 'Yanıltıcı metin'])['isError']);
        $this->assertSame('hidden', $listing->refresh()->status());
        $this->assertFalse($call('unhide_automation_market_listing', ['listing' => $listing->id, 'version' => 1])['isError']);
        $this->assertSame('published', $listing->refresh()->status());
        $this->assertSame('not_found', $call('get_automation_market_listing', ['listing' => 'yok'])['structuredContent']['code']);
    }

    public function test_both_languages_have_the_same_texts(): void
    {
        $keys = static fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/automation_market.php')));

        $this->assertSame($keys('tr'), $keys('en'));
    }
}
