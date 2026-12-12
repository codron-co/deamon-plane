<?php

namespace Tests\Feature\BotShield;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\PushBotShieldModeJob;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\User;
use App\Services\BotShield\BotShieldClient;
use App\Services\BotShield\BotShieldMode;
use App\Services\BotShield\BotShieldSwitch;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class BotShieldTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_client_signs_reads_and_allowlists_the_state(): void
    {
        $site = $this->site('shop');
        Http::fake([$this->url('shop') => Http::response(['ok' => true, 'bot_shield' => ['secret' => 'x'] + $this->state('observe', ['last_24h' => [
            'visitor' => 900, 'challenge' => 10, 'bot_limit' => 3, 'bot_block' => 2, 'bot_fake' => 1, 'would_challenge' => 7, 'Bad Key' => 5,
        ]])])]);

        $result = (new BotShieldClient)->get($site);

        $this->assertTrue($result->ok);
        $this->assertSame('observe', $result->state['effective_mode']);
        $this->assertSame(16, $result->state['stopped_24h']);
        $this->assertSame(7, $result->state['would_stop_24h']);
        $this->assertArrayNotHasKey('secret', $result->state);
        $this->assertArrayNotHasKey('Bad Key', $result->state['last_24h']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $this->signed($request, $site, ''));
    }

    public function test_set_sends_the_mode_and_auto_sends_null(): void
    {
        $site = $this->site('shop');
        $this->fakeCms();

        $this->assertTrue((new BotShieldClient)->set($site, BotShieldMode::Off)->ok);
        $this->assertTrue((new BotShieldClient)->set($site, BotShieldMode::Auto)->ok);

        $bodies = Http::recorded()->map(fn (array $pair): string => $pair[0]->body())->all();
        $this->assertSame(['{"mode":"off"}', '{"mode":null}'], $bodies);
        Http::assertSent(fn (Request $request): bool => $this->signed($request, $site, $request->body()));
    }

    public function test_an_ok_answer_without_the_sent_mode_is_not_applied(): void
    {
        $site = $this->site('shop');
        Http::fake([$this->url('shop') => Http::response(['ok' => true, 'bot_shield' => $this->state('enforce')])]);

        $result = app(BotShieldSwitch::class)->apply($site, BotShieldMode::Off);

        $this->assertSame('not_applied', $result->error);
        $this->assertSame('failed', BotShieldSwitch::stored($site->fresh())['state']);
    }

    public function test_command_needs_exactly_one_target_and_a_known_mode(): void
    {
        $this->site('shop');
        Http::fake();

        $this->artisan('bot-shield:mode off')->assertExitCode(2);
        $this->artisan('bot-shield:mode off --site=shop --all')->assertExitCode(2);
        $this->artisan('bot-shield:mode kapat --all')->assertExitCode(2);
        $this->artisan('bot-shield:mode off --site=yok')->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_dry_run_sends_and_records_nothing(): void
    {
        $site = $this->site('shop');
        Http::fake();

        $this->artisan('bot-shield:mode off --all --dry-run')->expectsOutputToContain('shop')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($site->fresh()->getAttribute('bot_shield_mode'));
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_fleet_command_visits_live_sites_in_groups_and_tolerates_an_older_cms(): void
    {
        config(['ops.bot_shield.batch_size' => 2, 'ops.bot_shield.batch_pause_seconds' => 5]);
        foreach (['a1', 'a2', 'a3', 'old'] as $slug) {
            $this->site($slug);
        }
        $this->site('draft', ['status' => SiteStatus::Draft]);
        $this->site('nokey', ['agent_secret_encrypted' => null]);
        $this->fakeCms(['old' => Http::response(['message' => 'Not Found'], 404)]);

        $code = Artisan::call('bot-shield:mode', ['mode' => 'off', '--all' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('3 ok, 1 not in this version, 1 skipped, 0 FAILED', $output);
        $this->assertStringNotContainsString('draft', $output);
        Http::assertSentCount(4);
        // Five sites in groups of two: a pause before the 3rd and the 5th.
        Sleep::assertSleptTimes(2);
        $this->assertSame('cms_too_old', BotShieldSwitch::stored(Site::query()->where('slug', 'old')->sole())['state']);
        $this->assertSame(3, AuditLog::query()->where('action', 'site.bot_shield.mode_changed')->count());
    }

    public function test_fleet_command_goes_on_after_a_failure_and_exits_non_zero(): void
    {
        $this->site('a1');
        $this->site('a2');
        $this->fakeCms(['a1' => Http::response([], 500)]);

        $code = Artisan::call('bot-shield:mode', ['mode' => 'off', '--all' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('http_500', Artisan::output());
        $this->assertSame('applied', BotShieldSwitch::stored(Site::query()->where('slug', 'a2')->sole())['state']);
    }

    public function test_a_late_job_pushes_the_newest_request(): void
    {
        $site = $this->site('shop');
        $this->fakeCms();
        Queue::fake();
        app(BotShieldSwitch::class)->queueFleet(BotShieldMode::Off);
        app(BotShieldSwitch::class)->apply($site, BotShieldMode::Enforce);

        (new PushBotShieldModeJob((string) $site->id))->handle(app(BotShieldSwitch::class));

        $this->assertSame(['{"mode":"enforce"}', '{"mode":"enforce"}'], Http::recorded()->map(fn (array $pair): string => $pair[0]->body())->all());
    }

    public function test_a_fleet_change_during_a_push_stays_pending(): void
    {
        $site = $this->site('shop');
        Queue::fake();
        Http::fake(function (Request $request) {
            app(BotShieldSwitch::class)->queueFleet(BotShieldMode::Off);

            return Http::response(['ok' => true, 'bot_shield' => $this->state('enforce')]);
        });

        app(BotShieldSwitch::class)->apply($site, BotShieldMode::Enforce);

        $stored = BotShieldSwitch::stored($site->fresh());
        $this->assertSame(['pending', 'off'], [$stored['state'], $stored['requested_mode']]);
    }

    public function test_job_retries_a_down_site_but_not_an_older_cms(): void
    {
        $down = $this->site('down');
        $old = $this->site('old');
        $this->fakeCms(['down' => Http::response([], 503), 'old' => Http::response([], 404)]);
        Queue::fake();
        app(BotShieldSwitch::class)->queueFleet(BotShieldMode::Off);

        (new PushBotShieldModeJob((string) $old->id))->handle(app(BotShieldSwitch::class));

        $this->expectException(RuntimeException::class);
        (new PushBotShieldModeJob((string) $down->id))->handle(app(BotShieldSwitch::class));
    }

    public function test_a_running_push_answers_busy_and_records_nothing(): void
    {
        $site = $this->site('shop');
        Http::fake();
        Cache::lock(BotShieldSwitch::lockKey($site), 60)->get();

        $result = app(BotShieldSwitch::class)->apply($site, BotShieldMode::Off, 0);

        $this->assertSame('push_in_progress', $result->error);
        $this->assertNull($site->fresh()->getAttribute('bot_shield_mode'));
        Http::assertNothingSent();
    }

    public function test_site_page_does_not_call_the_cms_and_the_panel_does(): void
    {
        $site = $this->site('shop');
        $this->actingAs($this->user(OpsRole::Operator));
        Http::fake(['*' => Http::response(['ok' => true, 'bot_shield' => $this->state('enforce', ['last_24h' => ['challenge' => 1200, 'bot_block' => 34]])])]);

        $this->get(route('ops.sites.show', $site))->assertOk()->assertSee(route('ops.sites.bot-shield.panel', $site), false);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'bot-shield'));

        $this->get(route('ops.sites.bot-shield.panel', $site))->assertOk()
            ->assertSee('1.234')
            ->assertSee('data-bot-shield-effective="enforce"', false)
            ->assertSee('<option value="enforce"', false);
    }

    public function test_panel_says_when_the_cms_is_older(): void
    {
        $site = $this->site('old');
        $this->fakeCms(['old' => Http::response([], 404)]);

        $this->actingAs($this->user(OpsRole::Viewer))->get(route('ops.sites.bot-shield.panel', $site))->assertOk()
            ->assertSee(__('bot_shield.errors.cms_too_old'))
            ->assertDontSee('data-bot-shield-mode', false);
    }

    public function test_panel_update_returns_the_new_card_and_audits(): void
    {
        $site = $this->site('shop');
        $this->fakeCms();
        $user = $this->user(OpsRole::Operator);

        $this->actingAs($user)->postJson(route('ops.sites.bot-shield.update', $site), ['mode' => 'off', 'fragment' => true])
            ->assertOk()
            ->assertJsonPath('bot_shield.effective_mode', 'off')
            ->assertJsonPath('plane.state', 'applied')
            ->assertJson(fn ($json) => $json->where('html', fn (string $html): bool => str_contains($html, 'data-bot-shield-effective="off"'))->etc());

        $audit = AuditLog::query()->where('action', 'site.bot_shield.mode_changed')->sole();
        $this->assertSame([$user->id, 'off'], [$audit->actor_user_id, $audit->after['mode']]);

        $this->postJson(route('ops.sites.bot-shield.update', $site), ['mode' => 'kapali'])->assertStatus(422);
        $this->actingAs($this->user(OpsRole::Viewer))->postJson(route('ops.sites.bot-shield.update', $site), ['mode' => 'off'])->assertForbidden();
    }

    public function test_mcp_tools_follow_abilities(): void
    {
        $user = $this->user(OpsRole::SuperAdmin);
        $names = fn (array $abilities): array => collect($this->rpc('tools/list', [], McpToken::issue($user, 'agent', $abilities)[1])['tools'])
            ->pluck('name')->filter(fn (string $name): bool => str_contains($name, 'bot_shield'))->values()->all();

        $this->assertSame(['get_bot_shield'], $names(['read']));
        $this->assertSame(['get_bot_shield', 'set_bot_shield'], $names(['read', 'write']));
        $this->assertSame(['get_bot_shield', 'set_bot_shield', 'set_bot_shield_fleet'], $names(['read', 'write', 'danger']));
    }

    public function test_mcp_reads_and_sets_one_site(): void
    {
        $site = $this->site('shop');
        $this->site('old');
        $this->fakeCms(['old' => Http::response([], 404)]);
        [, $plain] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write']);

        $set = $this->tool('set_bot_shield', ['site' => 'shop', 'mode' => 'observe'], $plain);
        $this->assertFalse($set['isError'], json_encode($set));
        $this->assertSame('observe', $set['structuredContent']['bot_shield']['effective_mode']);
        $this->assertArrayNotHasKey('html', $set['structuredContent']);

        $get = $this->tool('get_bot_shield', ['site' => 'shop.example.test'], $plain);
        $this->assertTrue($get['structuredContent']['supported']);
        $this->assertSame('applied', $get['structuredContent']['plane']['state']);

        $old = $this->tool('set_bot_shield', ['site' => 'old', 'mode' => 'off'], $plain);
        $this->assertFalse($old['isError'], json_encode($old));
        $this->assertFalse($old['structuredContent']['supported']);
        $this->assertSame('warning', $old['structuredContent']['type']);

        $fleet = $this->tool('get_bot_shield', [], $plain)['structuredContent']['fleet'];
        $this->assertSame([1, 1], [$fleet['counts']['applied'], $fleet['counts']['cms_too_old']]);

        $detail = $this->tool('get_site', ['site' => $site->slug], $plain)['structuredContent'];
        $this->assertSame('observe', ($detail['site'] ?? $detail)['bot_shield']['requested_mode']);
    }

    public function test_mcp_fleet_needs_confirmation_and_a_super_admin(): void
    {
        config(['ops.bot_shield.batch_size' => 2, 'ops.bot_shield.batch_pause_seconds' => 5]);
        Queue::fake();
        Http::fake();
        foreach (['a1', 'a2', 'a3'] as $slug) {
            $this->site($slug);
        }
        $this->site('nokey', ['agent_secret_encrypted' => null]);
        [, $admin] = McpToken::issue($this->user(OpsRole::SuperAdmin), 'agent', ['read', 'write', 'danger']);
        [, $operator] = McpToken::issue($this->user(OpsRole::Operator), 'agent', ['read', 'write', 'danger']);

        $this->assertSame('validation_error', $this->tool('set_bot_shield_fleet', ['mode' => 'off', 'confirmed' => false], $admin)['structuredContent']['code']);
        $this->assertSame('forbidden', $this->tool('set_bot_shield_fleet', ['mode' => 'off', 'confirmed' => true], $operator)['structuredContent']['code']);
        Queue::assertNothingPushed();

        $result = $this->tool('set_bot_shield_fleet', ['mode' => 'off', 'confirmed' => true], $admin);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame(3, $result['structuredContent']['queued_sites']);
        $this->assertSame(['nokey'], $result['structuredContent']['no_agent_secret']);
        Queue::assertPushed(PushBotShieldModeJob::class, 3);
        $this->assertCount(1, Queue::pushed(PushBotShieldModeJob::class, fn ($job): bool => $job->delay !== null));
        Http::assertNothingSent();
        $this->assertSame('bot_shield.fleet_requested', AuditLog::query()->sole()->action);
    }

    /**
     * A CMS that stores what it is sent; `$overrides` answer instead for a slug.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function fakeCms(array $overrides = []): void
    {
        $modes = [];
        Http::fake(function (Request $request) use (&$modes, $overrides) {
            $slug = explode('.', (string) parse_url($request->url(), PHP_URL_HOST))[0];
            if (isset($overrides[$slug])) {
                return $overrides[$slug];
            }
            if ($request->method() === 'POST') {
                $modes[$slug] = $request->data()['mode'];
            }

            return Http::response(['ok' => true, 'bot_shield' => $this->state($modes[$slug] ?? null)]);
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function state(?string $planeMode, array $extra = []): array
    {
        return $extra + [
            'enabled' => true, 'mode' => 'observe', 'plane_mode' => $planeMode, 'effective_mode' => $planeMode ?? 'observe',
            'level' => 'normal', 'level_until' => null, 'applied_at' => '2026-12-12T10:00:00+00:00', 'apply_error' => null,
            'ranges_updated_at' => null, 'keys_active' => 0, 'limits' => ['crawler_keys' => 1, 'crawler_rpm' => 60, 'crawler_daily' => null],
            'last_24h' => [],
        ];
    }

    private function signed(Request $request, Site $site, string $body): bool
    {
        return $request->header('X-Deamon-Signature')[0] === ControlPlaneAgentSignature::sign(
            (string) $site->agent_secret_encrypted, $request->header('X-Deamon-Timestamp')[0], $request->header('X-Deamon-Nonce')[0], $body,
        );
    }

    private function url(string $slug): string
    {
        return "https://{$slug}.example.test/internal/control/v1/bot-shield";
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function site(string $slug, array $attributes = []): Site
    {
        return Site::factory()->withSecrets()->create(array_merge([
            'slug' => $slug,
            'status' => SiteStatus::Active,
            'primary_domain' => $slug.'.example.test',
            'agent_base_url' => "https://{$slug}.example.test",
        ], $attributes));
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params, string $token): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params === [] ? new \stdClass : $params,
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result');
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structuredContent: array<string, mixed>}
     */
    private function tool(string $name, array $arguments, string $token): array
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass : $arguments], $token);
    }
}
