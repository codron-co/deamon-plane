<?php

namespace Tests\Feature\TrustedIps;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\DispatchTrustedIpsPushJob;
use App\Jobs\PushTrustedIpsJob;
use App\Jobs\ReconcileTrustedIpsPushJob;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\TrustedAgentIpSetting;
use App\Models\User;
use App\Services\Agent\AgentHealthResult;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Sites\SiteSettingsAfterDeploy;
use App\Services\TrustedIps\SiteTrustedIpsAgent;
use App\Services\TrustedIps\TrustedAgentIpList;
use App\Services\TrustedIps\TrustedAgentIpState;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrustedAgentIpsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://shop.example.test/internal/control/v1/trusted-ips';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
    }

    public function test_list_normalises_dedupes_and_keeps_labels(): void
    {
        $entries = TrustedAgentIpList::normalize([
            '212.154.90.79',
            ['ip' => '2A0E:0DB8:ABCD:0000::0001', 'label' => 'v6'],
            ['ip' => '212.154.90.79', 'label' => 'Ofis'],
            ' 91.198.174.0/24 ',
            '2a0e:db8:abcd::/48',
            '::ffff:212.154.90.0/120',
        ]);

        $this->assertSame([
            ['ip' => '212.154.90.79', 'label' => 'Ofis'],
            ['ip' => '2a0e:db8:abcd::1', 'label' => 'v6'],
            ['ip' => '91.198.174.0/24', 'label' => null],
            ['ip' => '2a0e:db8:abcd::/48', 'label' => null],
            ['ip' => '::ffff:212.154.90.0/120', 'label' => null],
        ], $entries);
    }

    public function test_text_parser_reads_ip_and_label_per_line(): void
    {
        $parsed = TrustedAgentIpList::parseText("# yorum\n212.154.90.79 Ofis\n\n72.62.117.147 # Coolify sunucusu\r\n31.97.79.49");

        $this->assertSame([
            ['ip' => '212.154.90.79', 'label' => 'Ofis'],
            ['ip' => '72.62.117.147', 'label' => 'Coolify sunucusu'],
            ['ip' => '31.97.79.49', 'label' => null],
        ], $parsed);
    }

    /**
     * @return array<string, array{0: list<mixed>}>
     */
    public static function badLists(): array
    {
        return [
            'ipv4 /23' => [['91.198.174.0/23']],
            'ipv4 /16' => [['91.198.0.0/16']],
            'all ipv4' => [['0.0.0.0/0']],
            'all ipv6' => [['::/0']],
            'ipv6 /47' => [['2a0e:db8:abcd::/47']],
            'ipv6 /32' => [['2a0e:db8::/32']],
            'mapped /119' => [['::ffff:212.154.90.0/119']],
            'garbage' => [['not-an-ip']],
            'bad prefix' => [['212.154.90.79/33']],
            'two slashes' => [['212.154.90.0/24/1']],
            'unspecified' => [['0.0.0.0']],
            'hostname' => [['example.com']],
            'unknown key' => [[['ip' => '212.154.90.79', 'note' => 'x']]],
            'private 10/8 host' => [['10.1.2.3']],
            'private 192.168' => [['192.168.1.0/24']],
            'private 172.16' => [['172.16.5.0/24']],
            'loopback' => [['127.0.0.1']],
            'loopback v6' => [['::1']],
            'link-local' => [['169.254.10.1']],
            'link-local v6' => [['fe80::1']],
            'unique local v6' => [['fd00:1234:5678::/48']],
            'cgnat' => [['100.64.1.0/24']],
            'documentation v4' => [['192.0.2.10']],
            'documentation v4 b' => [['198.51.100.0/24']],
            'documentation v4 c' => [['203.0.113.7']],
            'documentation v6' => [['2001:db8::1']],
            'reserved 240/4' => [['240.0.0.1']],
            'mapped private' => [['::ffff:10.0.0.1']],
            'cloudflare v4' => [['104.16.1.1']],
            'cloudflare v4 net' => [['162.158.10.0/24']],
            'cloudflare v6' => [['2606:4700:1234::/48']],
            'mapped cloudflare' => [['::ffff:104.16.1.0/120']],
        ];
    }

    /**
     * @param  list<mixed>  $input
     */
    #[DataProvider('badLists')]
    public function test_list_rejects_bad_entries(array $input): void
    {
        $this->expectException(ValidationException::class);
        TrustedAgentIpList::normalize($input);
    }

    public function test_canonical_names_why_an_entry_was_refused(): void
    {
        $cases = [
            '91.198.174.0/23' => 'too_broad',
            '2a0e:db8:abcd::/47' => 'too_broad',
            '::ffff:212.154.90.0/119' => 'too_broad',
            '100.64.1.0/24' => 'not_public',
            '203.0.113.0/24' => 'not_public',
            '2001:db8:1::/48' => 'not_public',
            '::ffff:192.168.0.1' => 'not_public',
            '173.245.48.10' => 'cloudflare',
            '2a06:98c0:1::/48' => 'cloudflare',
            '::ffff:104.16.1.1' => 'cloudflare',
        ];

        foreach ($cases as $input => $expected) {
            $error = null;
            $this->assertNull(TrustedAgentIpList::canonical($input, $error), $input);
            $this->assertSame($expected, $error, $input);
        }

        $this->assertSame('212.154.90.79', TrustedAgentIpList::canonical('212.154.90.79'));
        $this->assertSame('91.198.174.0/24', TrustedAgentIpList::canonical('91.198.174.0/24'));
        $this->assertSame('2a0e:db8:abcd::/48', TrustedAgentIpList::canonical('2a0e:db8:abcd::/48'));
    }

    public function test_list_rejects_more_than_fifty_unique_entries_but_counts_after_dedupe(): void
    {
        $fifty = array_map(fn (int $i): string => '91.198.174.'.$i, range(1, 50));
        $this->assertCount(50, TrustedAgentIpList::normalize([...$fifty, ...$fifty]));

        $this->expectException(ValidationException::class);
        TrustedAgentIpList::normalize([...$fifty, '91.198.174.51']);
    }

    public function test_super_admin_saves_the_list_from_the_panel_and_a_push_is_queued(): void
    {
        Queue::fake();
        $admin = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($admin)->get(route('ops.trusted-ips.edit'))->assertOk()->assertSee(__('trusted_ips.not_set'));

        $this->actingAs($admin)
            ->put(route('ops.trusted-ips.update'), ['list' => "212.154.90.79 Ofis\n72.62.117.147 Coolify sunucusu\n212.154.90.79"])
            ->assertRedirect(route('ops.trusted-ips.edit'))
            ->assertSessionHasNoErrors();

        $setting = TrustedAgentIpSetting::current();
        $this->assertTrue($setting->exists);
        $this->assertSame(['212.154.90.79', '72.62.117.147'], $setting->ips());
        $this->assertSame($admin->id, $setting->updated_by_user_id);
        Queue::assertPushed(DispatchTrustedIpsPushJob::class);

        $audit = AuditLog::query()->where('action', 'trusted_ips.updated')->sole();
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame('Ofis', $audit->after['entries'][0]['label']);

        $this->actingAs($admin)->get(route('ops.trusted-ips.edit'))
            ->assertOk()
            ->assertSee('212.154.90.79 Ofis')
            ->assertSee(__('trusted_ips.rollout.title'));
    }

    public function test_invalid_list_is_refused_with_errors_and_nothing_is_stored(): void
    {
        Queue::fake();

        $this->actingAs($this->user(OpsRole::SuperAdmin))
            ->from(route('ops.trusted-ips.edit'))
            ->put(route('ops.trusted-ips.update'), ['list' => "91.198.0.0/16\n10.1.2.3\n104.16.1.1\nfoo"])
            ->assertRedirect(route('ops.trusted-ips.edit'))
            ->assertSessionHasErrors('list');

        $this->assertFalse(TrustedAgentIpSetting::current()->exists);
        Queue::assertNothingPushed();
    }

    public function test_operator_and_viewer_cannot_change_the_list(): void
    {
        Queue::fake();

        foreach ([OpsRole::Operator, OpsRole::Viewer] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->put(route('ops.trusted-ips.update'), ['list' => '212.154.90.79'])->assertForbidden();
        }

        $this->actingAs($this->user(OpsRole::Operator))->get(route('ops.trusted-ips.edit'))->assertOk()->assertDontSee(__('trusted_ips.save'));

        $this->actingAs($this->user(OpsRole::Viewer))->post(route('ops.trusted-ips.push'))->assertForbidden();
        $this->assertFalse(TrustedAgentIpSetting::current()->exists);
    }

    public function test_viewing_the_list_needs_an_operator(): void
    {
        $this->setList(['212.154.90.79']);
        $viewer = $this->user(OpsRole::Viewer);

        $this->actingAs($viewer)->get(route('ops.trusted-ips.edit'))->assertForbidden();
        $this->actingAs($viewer)->getJson(route('ops.trusted-ips.edit'))->assertForbidden();

        $this->actingAs($this->user(OpsRole::Operator))->getJson(route('ops.trusted-ips.edit'))
            ->assertOk()
            ->assertJsonPath('entries.0.ip', '212.154.90.79');
    }

    public function test_the_setting_stays_a_single_row(): void
    {
        Queue::fake();
        $admin = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($admin)->put(route('ops.trusted-ips.update'), ['list' => '212.154.90.79'])->assertRedirect();
        $this->actingAs($admin)->put(route('ops.trusted-ips.update'), ['list' => '72.62.117.147'])->assertRedirect();

        $this->assertSame(1, TrustedAgentIpSetting::query()->count());
        $this->assertSame(['72.62.117.147'], TrustedAgentIpSetting::current()->ips());
        $this->assertSame(1, (int) TrustedAgentIpSetting::query()->value('singleton'));

        // The unique column refuses a second row even without the lock.
        $this->expectException(UniqueConstraintViolationException::class);
        (new TrustedAgentIpSetting(['entries' => [], 'ips_hash' => TrustedAgentIpList::hash([])]))->save();
    }

    public function test_a_push_waits_while_another_push_to_the_same_site_holds_the_lock(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site();
        Http::fake([self::URL => Http::response($this->cmsAnswer(['212.154.90.79']))]);

        $held = Cache::lock(SiteTrustedIpsAgent::lockKey($site), 60);
        $this->assertTrue($held->get());

        $this->assertNull(app(SiteTrustedIpsAgent::class)->push($site));

        $job = (new PushTrustedIpsJob($site->id))->withFakeQueueInteractions();
        $job->handle(app(SiteTrustedIpsAgent::class));
        $job->assertReleased(PushTrustedIpsJob::BUSY_RELEASE_SECONDS);

        $this->actingAs($this->user(OpsRole::Operator))
            ->postJson(route('ops.trusted-ips.push'), ['site' => $site->slug])
            ->assertStatus(409)
            ->assertJsonPath('error', 'push_in_progress');

        Http::assertNothingSent();
        $this->assertNull($site->fresh()->getAttribute('trusted_ips_push_error'));

        $held->release();
        $this->assertTrue(app(SiteTrustedIpsAgent::class)->push($site));
        // Released after the push: the next one gets it.
        $this->assertTrue(Cache::lock(SiteTrustedIpsAgent::lockKey($site), 1)->get());
    }

    public function test_push_sends_the_exact_signed_body_and_records_success(): void
    {
        $this->setList(['212.154.90.79', '72.62.117.147']);
        $site = $this->site(['last_health_payload' => ['deamon_version' => '1.2.130', 'trusted_ips' => ['count' => 0, 'updated_at' => null]]]);
        $secret = (string) $site->agent_secret_encrypted;

        Http::fake([self::URL => Http::response($this->cmsAnswer(['212.154.90.79', '72.62.117.147']))]);

        $this->assertTrue(app(SiteTrustedIpsAgent::class)->push($site));

        Http::assertSent(function (Request $request) use ($secret): bool {
            $timestamp = (string) ($request->header(ControlPlaneAgentContract::HEADER_TIMESTAMP)[0] ?? '');
            $nonce = (string) ($request->header(ControlPlaneAgentContract::HEADER_NONCE)[0] ?? '');
            $signature = (string) ($request->header(ControlPlaneAgentContract::HEADER_SIGNATURE)[0] ?? '');

            return $request->method() === 'POST'
                && $request->url() === self::URL
                && $request->body() === '{"ips":["212.154.90.79","72.62.117.147"]}'
                && ControlPlaneAgentSignature::matches($secret, $timestamp, $nonce, $request->body(), $signature);
        });

        $site->refresh();
        $this->assertSame(TrustedAgentIpState::IN_SYNC, TrustedAgentIpState::forSite($site));
        $this->assertNull($site->getAttribute('trusted_ips_push_error'));
    }

    public function test_empty_list_pushes_an_empty_array(): void
    {
        $this->setList([]);
        $site = $this->site();
        Http::fake([self::URL => Http::response($this->cmsAnswer([]))]);

        $this->assertTrue(app(SiteTrustedIpsAgent::class)->push($site));
        Http::assertSent(fn (Request $request): bool => $request->body() === '{"ips":[]}');
    }

    public function test_push_records_cms_validation_failure(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site();
        Http::fake([self::URL => Http::response(['ok' => false, 'error' => 'validation_failed', 'message' => 'bad ip'], 422)]);

        $this->assertFalse(app(SiteTrustedIpsAgent::class)->push($site));

        $site->refresh();
        $this->assertSame('validation_failed: bad ip', $site->getAttribute('trusted_ips_push_error'));
        $this->assertSame(TrustedAgentIpState::FAILED, TrustedAgentIpState::forSite($site));
    }

    public function test_push_skips_an_older_cms_and_a_site_without_agent_secret(): void
    {
        $this->setList(['212.154.90.79']);
        Http::fake();

        $old = $this->site(['last_health_payload' => ['deamon_version' => '1.2.100']]);
        $this->assertFalse(app(SiteTrustedIpsAgent::class)->push($old));
        $this->assertSame('cms_too_old', $old->fresh()->getAttribute('trusted_ips_push_error'));
        $this->assertSame(TrustedAgentIpState::CMS_TOO_OLD, TrustedAgentIpState::forSite($old->fresh()));

        $bare = Site::factory()->create(['status' => SiteStatus::Active, 'agent_secret_encrypted' => null]);
        $this->assertFalse(app(SiteTrustedIpsAgent::class)->push($bare));
        $this->assertSame('no_agent_secret', $bare->fresh()->getAttribute('trusted_ips_push_error'));

        Http::assertNothingSent();
    }

    public function test_an_older_cms_answering_404_after_a_deploy_is_recorded_as_too_old(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site(['last_health_payload' => ['deamon_version' => '1.2.100']]);
        Http::fake([self::URL => Http::response('', 404)]);

        (new PushTrustedIpsJob((string) $site->id, ignoreCapability: true))->handle(app(SiteTrustedIpsAgent::class));

        $this->assertSame('cms_too_old', $site->fresh()->getAttribute('trusted_ips_push_error'));
    }

    public function test_job_throws_on_a_retryable_failure(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site();
        Http::fake([self::URL => Http::response('', 500)]);

        $this->expectException(\RuntimeException::class);
        (new PushTrustedIpsJob((string) $site->id))->handle(app(SiteTrustedIpsAgent::class));
    }

    public function test_dispatch_fans_out_to_live_sites_with_a_secret_spaced_out(): void
    {
        $this->setList(['212.154.90.79']);
        $first = $this->site();
        $second = $this->site(['slug' => 'second', 'primary_domain' => 'second.example.test', 'agent_base_url' => 'https://second.example.test']);
        Site::factory()->create(['status' => SiteStatus::Active, 'agent_secret_encrypted' => null]);
        Site::factory()->withSecrets()->create(['status' => SiteStatus::Archived]);

        Queue::fake([PushTrustedIpsJob::class]);
        (new DispatchTrustedIpsPushJob)->handle();

        Queue::assertPushed(PushTrustedIpsJob::class, 2);
        Queue::assertPushed(PushTrustedIpsJob::class, fn (PushTrustedIpsJob $job): bool => in_array($job->siteId, [(string) $first->id, (string) $second->id], true));
        Queue::assertPushed(PushTrustedIpsJob::class, fn (PushTrustedIpsJob $job): bool => $job->delay !== null);
        $this->assertNotNull(TrustedAgentIpSetting::current()->last_pushed_at);
    }

    public function test_nothing_is_dispatched_before_a_list_is_saved(): void
    {
        $this->site();
        Queue::fake([PushTrustedIpsJob::class]);

        (new DispatchTrustedIpsPushJob)->handle();
        app(SiteSettingsAfterDeploy::class)->dispatch(Site::query()->firstOrFail());

        Queue::assertNotPushed(PushTrustedIpsJob::class);
    }

    public function test_after_deploy_pushes_to_a_site_without_the_current_list_only(): void
    {
        $this->setList(['212.154.90.79']);
        $stale = $this->site();
        $current = $this->site([
            'slug' => 'current',
            'trusted_ips_pushed_at' => now(),
            'trusted_ips_pushed_hash' => TrustedAgentIpList::hash(['212.154.90.79']),
        ]);

        Queue::fake();
        app(SiteSettingsAfterDeploy::class)->dispatch($stale);
        app(SiteSettingsAfterDeploy::class)->dispatch($current);
        app(SiteSettingsAfterDeploy::class)->dispatchTrustedIps($current);

        Queue::assertPushed(PushTrustedIpsJob::class, 1);
        Queue::assertPushed(PushTrustedIpsJob::class, fn (PushTrustedIpsJob $job): bool => $job->siteId === (string) $stale->id
            && $job->ignoreCapability
            && $job->delay !== null);
    }

    public function test_a_changed_list_makes_an_in_sync_site_pending(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site([
            'trusted_ips_pushed_at' => now(),
            'trusted_ips_pushed_hash' => TrustedAgentIpList::hash(['212.154.90.79']),
        ]);
        $this->assertSame(TrustedAgentIpState::IN_SYNC, TrustedAgentIpState::forSite($site));

        $this->setList(['212.154.90.79', '72.62.117.147']);
        $this->assertSame(TrustedAgentIpState::PENDING, TrustedAgentIpState::forSite($site->fresh()));
    }

    public function test_reconcile_pushes_pending_and_upgraded_sites_and_leaves_old_ones(): void
    {
        $this->setList(['212.154.90.79']);
        $pending = $this->site(['last_health_payload' => ['deamon_version' => '1.2.130', 'trusted_ips' => ['count' => 0]]]);
        $old = $this->site([
            'slug' => 'old',
            'primary_domain' => 'old.example.test',
            'agent_base_url' => 'https://old.example.test',
            'last_health_payload' => ['deamon_version' => '1.2.100'],
            'trusted_ips_push_failed_at' => now(),
            'trusted_ips_push_error' => 'cms_too_old',
        ]);

        Http::fake([self::URL => Http::response($this->cmsAnswer(['212.154.90.79']))]);
        (new ReconcileTrustedIpsPushJob)->handle(app(SiteTrustedIpsAgent::class));

        Http::assertSentCount(1);
        $this->assertSame(TrustedAgentIpState::IN_SYNC, TrustedAgentIpState::forSite($pending->fresh()));
        $this->assertSame(TrustedAgentIpState::CMS_TOO_OLD, TrustedAgentIpState::forSite($old->fresh()));
    }

    public function test_summary_counts_states_and_lists_failing_slugs(): void
    {
        $this->setList(['212.154.90.79']);
        $this->site(['slug' => 'ok', 'trusted_ips_pushed_at' => now(), 'trusted_ips_pushed_hash' => TrustedAgentIpList::hash(['212.154.90.79'])]);
        $this->site(['slug' => 'bad', 'trusted_ips_push_failed_at' => now(), 'trusted_ips_push_error' => 'http_500']);
        $this->site(['slug' => 'old', 'trusted_ips_push_failed_at' => now(), 'trusted_ips_push_error' => 'cms_too_old']);
        $this->site(['slug' => 'new']);

        $summary = TrustedAgentIpState::summary();

        $this->assertSame(1, $summary['counts']['in_sync']);
        $this->assertSame(1, $summary['counts']['failed']);
        $this->assertSame(1, $summary['counts']['cms_too_old']);
        $this->assertSame(1, $summary['counts']['pending']);
        $this->assertSame('bad', $summary['failed'][0]['slug']);
        $this->assertSame(['old'], $summary['cms_too_old']);
        $this->assertSame(['new'], $summary['pending']);
    }

    public function test_health_keeps_the_trusted_ips_capability(): void
    {
        $result = AgentHealthResult::fromCmsPayload([
            'deamon_version' => '1.2.130',
            'trusted_ips' => ['count' => 3, 'updated_at' => '2026-12-11T10:00:00+03:00'],
            'agent_pass' => ['active' => 1],
        ], 200);

        $this->assertSame(['count' => 3, 'updated_at' => '2026-12-11T10:00:00+03:00'], $result->summary['trusted_ips']);
        $this->assertSame(['supported' => true], $result->summary['agent_pass']);
    }

    public function test_site_page_shows_the_trusted_ip_line(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site(['trusted_ips_push_failed_at' => now(), 'trusted_ips_push_error' => 'http_500']);

        $this->actingAs($this->user(OpsRole::SuperAdmin))
            ->get(route('ops.sites.show', $site))
            ->assertOk()
            ->assertSee('data-trusted-ips-state="failed"', false);
    }

    public function test_push_command_pushes_one_site(): void
    {
        $this->setList(['212.154.90.79']);
        $site = $this->site();
        Http::fake([self::URL => Http::response($this->cmsAnswer(['212.154.90.79']))]);

        $this->artisan('ops:trusted-ips-push', ['--site' => $site->slug])->assertSuccessful();
        $this->assertSame(TrustedAgentIpState::IN_SYNC, TrustedAgentIpState::forSite($site->fresh()));
    }

    /**
     * @param  list<string>  $ips
     */
    private function setList(array $ips): void
    {
        TrustedAgentIpSetting::saveEntries(array_map(fn (string $ip): array => ['ip' => $ip, 'label' => null], $ips), null);
    }

    /**
     * @param  list<string>  $ips
     * @return array<string, mixed>
     */
    private function cmsAnswer(array $ips): array
    {
        return ['ok' => true, 'trusted_ips' => ['ips' => $ips, 'source' => 'plane', 'updated_at' => now()->toIso8601String(), 'env_ips' => []]];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function site(array $attributes = []): Site
    {
        $site = Site::factory()->withSecrets()->create(array_merge([
            'status' => SiteStatus::Active,
            'primary_domain' => ($attributes['slug'] ?? 'shop').'.example.test',
            'agent_base_url' => 'https://shop.example.test',
        ], array_intersect_key($attributes, array_flip(['slug', 'primary_domain', 'agent_base_url', 'last_health_payload']))));

        $columns = array_diff_key($attributes, array_flip(['slug', 'primary_domain', 'agent_base_url', 'last_health_payload']));
        if ($columns !== []) {
            Site::query()->whereKey($site->id)->toBase()->update($columns);
        }

        return $site->fresh();
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
