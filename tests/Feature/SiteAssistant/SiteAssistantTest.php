<?php

namespace Tests\Feature\SiteAssistant;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\PushSiteAssistantJob;
use App\Mcp\Tools\RouteToolCatalog;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Agent\SiteHealthChecker;
use App\Services\SiteAssistant\AssistantClaim;
use App\Services\SiteAssistant\AssistantQueue;
use App\Services\SiteAssistant\AssistantState;
use App\Services\SiteAssistant\AssistantSwitch;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/** Shapes come from the contract file shared with the CMS repository. */
class SiteAssistantTest extends TestCase
{
    use RefreshDatabase;

    /** The CMS repository checks its copy against the same hash. */
    private const CONTRACT_SHA256 = 'a2df842d5ff4418b1f437100745f60e8f869498fbf7a38ccddd450a443bc2b4d';

    private const SECRET = 'assistant-secret-shop';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        Sleep::fake();
    }

    public function test_the_contract_file_is_the_agreed_one(): void
    {
        $this->assertSame(self::CONTRACT_SHA256, hash_file('sha256', base_path('tests/Fixtures/site-assistant-contract.json')));
        $this->assertSame(self::contract('base_path'), ControlPlaneAgentContract::SITE_ASSISTANT_PATH);
        $this->assertSame(str_replace('{request}', '', self::contract('mcp_path')), ControlPlaneAgentContract::SITE_ASSISTANT_MCP_PATH);
    }

    /** Every call sends the agreed body, signed, and reads the agreed answer. */
    public function test_a_worker_run_speaks_the_contract(): void
    {
        $site = $this->site(open: true);
        $this->fakeCms();
        $calls = self::contract('calls');
        $queue = app(AssistantQueue::class);

        $this->assertTrue(app(AssistantSwitch::class)->push($site));
        $requests = $queue->requests($site)->data['requests'];
        $this->assertSame($calls['requests']['answer']['requests'], $requests);
        $claim = $queue->claim($site, $requests[0]['id'], $calls['claim']['body']['worker']);
        $this->assertInstanceOf(AssistantClaim::class, $claim);
        $this->assertSame('https://shop.test/mcp/admin/istek/'.$requests[0]['id'], $claim->endpoint);
        $this->assertSame('Bearer '.$calls['claim']['answer']['claim']['token'], $claim->authorization());
        $this->assertEqualsWithDelta(900, now()->diffInSeconds($claim->expiresAt()), 1);
        $this->assertTrue($queue->renew($site, $claim));
        $this->assertSame(['status' => 'new', 'handed_over' => false], $queue->finish($site, $claim)->data);

        foreach (['configure', 'requests', 'claim', 'renew', 'finish'] as $name) {
            $call = $calls[$name];
            Http::assertSent(function (Request $request) use ($call): bool {
                $body = $call['body'] === null ? '' : ControlPlaneAgentContract::encodeJson($call['body']);

                return $request->method() === $call['method'] && $request->url() === $this->url($call['path']) && $request->body() === $body && $this->signed($request);
            });
        }
        $nonces = Http::recorded()->map(static fn (array $pair): string => $pair[0]->header('X-Deamon-Nonce')[0]);
        $this->assertSame($nonces->count(), $nonces->unique()->count());
    }

    public function test_every_refusal_of_the_contract_is_understood(): void
    {
        $site = $this->site(open: true);
        foreach (self::contract('refusals') as $code => $refusal) {
            $this->fakeCms(['/claim' => Http::response($refusal['answer'], $refusal['status'])]);
            $result = app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one');
            $this->assertSame([false, $code], [$result->ok, $result->error]);
            $this->assertSame($refusal['answer']['retry_after'] ?? null, $result->retryAfter);
        }
        // Anything else a site says is reduced to Plane's own code.
        $this->fakeCms(['/claim' => Http::response(['ok' => false, 'error' => 'dasc_secret said so'], 409)]);
        $this->assertSame('http_409', app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
    }

    public function test_a_claim_answer_that_is_not_the_agreed_one_is_refused(): void
    {
        $site = $this->site(open: true);
        $good = self::contract('calls.claim.answer');
        foreach ([['request' => '01KD8Y3V5N7Q9S1T3W5X7Z9XXX'], ['token' => 'dmcp_'.str_repeat('a', 48)], ['token' => "dasc_x\r\nX: y"], ['expires_in' => '900'], ['id' => '../x']] as $change) {
            $this->fakeCms(['/claim' => Http::response(array_replace_recursive($good, ['claim' => $change]))]);
            $this->assertSame('invalid_response', app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
        }
        $this->fakeCms(['/claim' => Http::response('', 302, ['Location' => 'https://evil.test/'])]);
        $this->assertSame('http_302', app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'evil.test'));
    }

    public function test_the_key_is_not_stored_logged_dumped_or_queued(): void
    {
        $lines = [];
        Log::listen(static function ($event) use (&$lines): void {
            $lines[] = $event->message.json_encode($event->context);
        });
        $site = $this->site(open: true);
        $this->fakeCms();
        $queue = app(AssistantQueue::class);
        $claim = $queue->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one');
        $this->fakeCms(['/finish' => Http::response('boom', 500)]);
        $queue->finish($site, $claim, true);

        $token = self::contract('calls.claim.answer.claim.token');
        $dump = implode("\n", $lines).print_r($claim, true).json_encode($claim).json_encode((array) $claim, JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            $dump .= json_encode(DB::table($table)->get());
        }
        $this->assertStringNotContainsString($token, $dump);
        $this->expectException(LogicException::class);
        serialize($claim);
    }

    public function test_off_by_default_and_nothing_is_asked_while_closed(): void
    {
        $site = $this->site();
        $this->markWaiting($site);
        $queue = app(AssistantQueue::class);

        $this->assertSame(AssistantState::Off, AssistantSwitch::state($site));
        $this->assertCount(0, $queue->waitingSites());
        $this->assertSame(AssistantQueue::CLOSED, $queue->requests($site)->error);
        $this->assertSame(AssistantQueue::CLOSED, $queue->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
        Http::assertNothingSent();
    }

    public function test_only_a_super_admin_opens_a_site(): void
    {
        $site = $this->site();
        $this->fakeCms();
        foreach ([OpsRole::Operator, OpsRole::Viewer] as $role) {
            $this->actingAs($this->user($role))->put(route('ops.sites.assistant.update', $site), ['enabled' => 1])->assertForbidden();
            $this->put(route('ops.site-assistant.stop'), ['stopped' => 1])->assertForbidden();
            $this->get(route('ops.sites.show', $site))->assertOk()->assertDontSee('data-site-assistant', false);
        }
        $this->actingAs($this->user(OpsRole::Operator))->get(route('ops.settings'))->assertOk()->assertDontSee('site-assistant-heading', false);
        Http::assertNothingSent();

        $this->actingAs($this->user(OpsRole::SuperAdmin))->put(route('ops.sites.assistant.update', $site), ['enabled' => 1])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(AssistantState::On, AssistantSwitch::state($site->fresh()));
        $this->get(route('ops.sites.show', $site))->assertOk()->assertSee('data-site-assistant="on"', false)->assertSee('aria-checked="true"', false);
        $this->get(route('ops.settings'))->assertOk()->assertSee('site-assistant-heading', false);
        $this->assertSame('site.assistant.enabled', AuditLog::query()->latest('id')->firstOrFail()->action);
    }

    public function test_closing_reaches_the_site_at_once_and_holds_even_when_it_does_not(): void
    {
        Queue::fake();
        $site = $this->site(open: true);
        $this->fakeCms(['/configure' => Http::failedConnection()]);
        $this->actingAs($this->user(OpsRole::SuperAdmin))->put(route('ops.sites.assistant.update', $site), ['enabled' => 0])->assertSessionHas('status');

        $this->assertSame(AssistantState::Closing, AssistantSwitch::state($site->fresh()));
        $this->assertSame(AssistantQueue::CLOSED, app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
        Queue::assertPushed(PushSiteAssistantJob::class, static fn (PushSiteAssistantJob $job): bool => $job->siteId === (string) $site->id && $job->queue === 'critical');

        $this->fakeCms();
        (new PushSiteAssistantJob((string) $site->id))->handle(app(AssistantSwitch::class));
        $this->assertSame(AssistantState::Off, AssistantSwitch::state($site->fresh()));
        $this->assertFalse($this->lastConfigure()['enabled']);
    }

    public function test_stop_all_closes_every_open_site_and_resume_restores_the_choice(): void
    {
        [$first, $second, $closed] = [$this->site('shop', true), $this->site('cafe', true), $this->site('law')];
        $this->fakeCms();
        $claim = app(AssistantQueue::class)->claim($first, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one');
        $this->markWaiting($first);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->put(route('ops.site-assistant.stop'), ['stopped' => 1])->assertSessionHas('status');

        // The queue is synchronous here: both open sites were told, the closed one was left alone.
        $told = Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/configure'));
        $this->assertEqualsCanonicalizing([$this->url('/configure', 'shop'), $this->url('/configure', 'cafe')], $told->map(static fn (array $pair): string => $pair[0]->url())->values()->all());
        $this->assertSame([false], $told->map(static fn (array $pair): bool => json_decode($pair[0]->body(), true)['enabled'])->unique()->values()->all());
        $queue = app(AssistantQueue::class);
        $this->assertCount(0, $queue->waitingSites());
        $this->assertFalse($queue->renew($first, $claim));
        $this->assertSame(AssistantState::Stopped, AssistantSwitch::state($first->fresh()));
        $this->assertSame(AssistantState::Off, AssistantSwitch::state($closed->fresh()));
        // Giving a request back still works after the stop.
        $this->assertTrue($queue->finish($first, $claim)->ok);

        $this->put(route('ops.site-assistant.stop'), ['stopped' => 0]);
        $this->assertSame([AssistantState::On, AssistantState::On, AssistantState::Off], array_map(static fn (Site $site): AssistantState => AssistantSwitch::state($site->fresh()), [$first, $second, $closed]));
        $this->assertSame(['site_assistant.stopped', 'site_assistant.resumed'], AuditLog::query()->where('action', 'like', 'site_assistant.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_one_site_that_does_not_answer_does_not_hold_up_the_stop(): void
    {
        [$dead, $alive] = [$this->site('shop', true), $this->site('cafe', true)];
        $this->fakeCms(['/configure' => fn (Request $request) => str_contains($request->url(), 'shop.test') ? Http::failedConnection()($request) : self::configured($request)]);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->put(route('ops.site-assistant.stop'), ['stopped' => 1])->assertSessionHas('status');

        $this->assertSame(3, $alive->fresh()->assistant_pushed_revision);
        $this->assertSame([2, 'timeout'], [$dead->fresh()->assistant_pushed_revision, $dead->fresh()->assistant_push_error]);
        $this->assertFalse(AssistantSwitch::allows($dead));
    }

    public function test_every_change_carries_a_higher_revision_and_a_restored_plane_catches_up(): void
    {
        $site = $this->site();
        $this->fakeCms();
        $switch = app(AssistantSwitch::class);
        $switch->set($site, true);
        $switch->set($site, false);
        $switch->set($site, true);
        $this->assertSame([1, 2, 3], Http::recorded()->map(static fn (array $pair): int => json_decode($pair[0]->body(), true)['revision'])->values()->all());

        // The site is at 5, Plane came back from a backup at 3: "on" is refused once, then sent past it.
        $this->fakeCms(['/configure' => static fn (Request $request) => json_decode($request->body(), true)['revision'] < 5
            ? Http::response(self::contract('refusals.stale_revision.answer'), 409)
            : self::configured($request)]);
        $this->assertTrue($switch->push($site));
        $this->assertSame([6, 6], [$site->fresh()->assistant_revision, $site->fresh()->assistant_pushed_revision]);
    }

    public function test_an_older_cms_and_a_closed_module_are_told_apart_and_not_opened(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $old = $this->site('old', health: ['deamon_version' => '1.9.0']);
        $off = $this->site('law', health: ['deamon_version' => '2.0.5', 'site_requests' => self::contract('health.module_off')]);
        $bare = $this->site('bare');
        $bare->forceFill(['agent_secret_encrypted' => null])->save();

        foreach ([[$old, AssistantState::Unsupported], [$off, AssistantState::ModuleOff], [$bare, AssistantState::NoAgent]] as [$site, $state]) {
            $this->assertSame($state, AssistantSwitch::state($site));
            $this->put(route('ops.sites.assistant.update', $site), ['enabled' => 1])->assertSessionHas('error', __('site_assistant.hints.'.$state->value));
            $this->assertFalse($site->fresh()->assistant_enabled);
            $this->get(route('ops.sites.show', $site))->assertOk()->assertSee('data-site-assistant="'.$state->value.'"', false)->assertSee(__('site_assistant.hints.'.$state->value));
        }
        Http::assertNothingSent();
    }

    public function test_opening_a_site_that_does_not_answer_is_saved_and_said(): void
    {
        Queue::fake();
        $site = $this->site();
        $this->fakeCms(['/configure' => Http::failedConnection()]);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->putJson(route('ops.sites.assistant.update', $site), ['enabled' => 1])
            ->assertOk()->assertJson(['ok' => true, 'type' => 'warning', 'message' => __('site_assistant.flash.failed')]);
        $this->assertSame(AssistantState::Failed, AssistantSwitch::state($site->fresh()));
        Queue::assertPushed(PushSiteAssistantJob::class);
    }

    public function test_a_site_that_lost_the_module_can_still_be_closed(): void
    {
        $site = $this->site(open: true);
        $this->fakeCms(['/configure' => Http::response('', 404)]);

        app(AssistantSwitch::class)->set($site, false);
        $this->assertSame([false, null], [$site->fresh()->assistant_enabled, $site->fresh()->assistant_push_error]);
        app(AssistantSwitch::class)->set($site, true);
        $this->assertSame([AssistantState::Failed, 'not_there'], [AssistantSwitch::state($site->fresh()), $site->fresh()->assistant_push_error]);
    }

    public function test_the_push_job_retries_only_what_can_change(): void
    {
        $site = $this->site(open: true);
        $this->fakeCms(['/configure' => Http::response('', 404)]);
        (new PushSiteAssistantJob((string) $site->id))->handle(app(AssistantSwitch::class));

        $this->fakeCms(['/configure' => Http::response('', 503)]);
        $this->expectException(RuntimeException::class);
        (new PushSiteAssistantJob((string) $site->id))->handle(app(AssistantSwitch::class));
    }

    public function test_the_health_poll_notices_waiting_requests_and_repairs_a_difference(): void
    {
        $site = $this->site(open: true);
        $report = ['enabled' => true, 'revision' => 1, 'waiting' => 1];
        $this->fakeCms(health: $report);
        app(SiteHealthChecker::class)->check($site);
        $this->assertNotNull($site->fresh()->assistant_waiting_at);
        $this->assertCount(0, $this->configures());

        // The site says "off" though it is open here (missed push, restored backup): sent again.
        $this->fakeCms(health: ['enabled' => false] + $report);
        app(SiteHealthChecker::class)->check($site->fresh());
        $this->assertSame([true], $this->configures());

        // And "on" though Plane has it closed, also on a site Plane never opened.
        $stranger = $this->site('cafe');
        app(SiteHealthChecker::class)->check($stranger);
        $this->fakeCms(health: $report);
        app(SiteHealthChecker::class)->check($stranger->fresh());
        $this->assertSame([false], $this->configures());
    }

    public function test_a_signal_that_comes_while_the_site_is_asked_is_not_lost(): void
    {
        $site = $this->site(open: true);
        $body = (string) json_encode(self::contract('signal'));
        $this->signal($site, $body)->assertOk();
        $held = self::contract('calls.requests.answer');
        $held['requests'][0]['claimed_until'] = '2026-12-26T09:15:00+00:00';
        $queue = app(AssistantQueue::class);
        $this->assertTrue($queue->waitingSites()->first()->is($site));

        // The mark is a minute old; the second customer message comes through the real endpoint during the question.
        $this->travel(1)->minutes();
        $this->fakeCms(['/requests' => function () use ($held, $site, $body) {
            $this->signal($site, $body)->assertOk();

            return Http::response($held);
        }]);
        $this->assertSame([], $queue->requests($site)->data['requests']);
        $this->assertCount(1, $queue->waitingSites());

        $this->fakeCms(['/requests' => Http::response($held)]);
        $queue->requests($site);
        $this->assertCount(0, $queue->waitingSites());
        $this->assertNull($site->fresh()->assistant_waiting_at);
    }

    public function test_sites_that_cannot_be_served_do_not_take_the_place_of_others(): void
    {
        $queue = app(AssistantQueue::class);
        $stuck = collect(range(1, 20))->map(fn (int $number): Site => $this->site('stuck'.$number, true))->each(fn (Site $site) => $this->markWaiting($site));
        $this->travel(1)->minutes();
        $good = $this->site('good', true);
        AssistantQueue::markWaiting($good);
        $this->assertFalse($queue->waitingSites()->contains($good));

        $this->fakeCms([
            '/requests' => static fn (Request $request) => str_contains($request->url(), 'stuck1.') ? Http::response(self::contract('calls.requests.answer')) : Http::response('', 503),
            '/claim' => Http::response(self::contract('refusals.daily_limit.answer'), 409),
        ]);
        foreach ($queue->waitingSites() as $site) {
            if ($queue->requests($site)->ok) {
                $this->assertSame('daily_limit', $queue->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one')->error);
            }
        }
        $this->assertSame([$good->slug], $queue->waitingSites()->pluck('slug')->all());

        // A minute later the silent ones are asked again, then after two, then four; the full one after an hour.
        foreach ([1, 2, 4] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->assertCount(20, $queue->waitingSites(50));
            foreach ($stuck->slice(1) as $site) {
                $queue->requests($site);
            }
            $this->assertCount(1, $queue->waitingSites());
        }
        $this->travel(60)->minutes();
        $this->assertCount(21, $queue->waitingSites(50));

        // A new message from the site ends its pause at once.
        $queue->requests($stuck[5]);
        $this->assertFalse($queue->waitingSites(50)->contains($stuck[5]));
        $this->signal($stuck[5], (string) json_encode(self::contract('signal')))->assertOk();
        $this->assertTrue($queue->waitingSites(50)->contains($stuck[5]));
    }

    #[TestWith(['requests', 503])]
    #[TestWith(['claim', 503])]
    #[TestWith(['claim', 409])]
    public function test_a_signal_during_a_question_that_fails_is_not_paused_away(string $call, int $status): void
    {
        $site = $this->site(open: true);
        $this->markWaiting($site);
        $signalled = false;
        $answer = function () use ($site, $status, &$signalled) {
            if (! $signalled) {
                $signalled = true;
                $this->signal($site, (string) json_encode(self::contract('signal')))->assertOk();
            }

            return $status === 409 ? Http::response(self::contract('refusals.daily_limit.answer'), 409) : Http::response('', 503);
        };
        $this->fakeCms(['/'.$call => $answer]);
        $queue = app(AssistantQueue::class);
        $ask = static fn () => $call === 'requests' ? $queue->requests($site) : $queue->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one');

        $this->assertFalse($ask()->ok);
        $this->assertTrue($signalled);
        $this->assertCount(1, $queue->waitingSites());

        // Asked again without a signal in between, the site waits out its pause.
        $this->assertFalse($ask()->ok);
        $this->assertCount(0, $queue->waitingSites());
    }

    public function test_a_refusal_about_one_request_does_not_pause_the_site(): void
    {
        $site = $this->site(open: true);
        $this->markWaiting($site);
        foreach (['already_claimed', 'request_unavailable', 'attempts_exhausted'] as $code) {
            $this->fakeCms(['/claim' => Http::response(self::contract('refusals.'.$code.'.answer'), 409)]);
            app(AssistantQueue::class)->claim($site, '01KD8Y3V5N7Q9S1T3W5X7Z9ABC', 'worker-one');
            $this->assertCount(1, app(AssistantQueue::class)->waitingSites());
        }
    }

    public function test_the_health_poll_closes_a_push_that_was_never_answered(): void
    {
        Queue::fake();
        foreach ([true, false] as $wanted) {
            // The site took it, the answer got lost.
            $site = $this->site($wanted ? 'shop' : 'cafe', ! $wanted);
            $this->fakeCms(['/configure' => Http::failedConnection()]);
            app(AssistantSwitch::class)->set($site, $wanted);
            $this->assertSame($wanted ? AssistantState::Failed : AssistantState::Closing, AssistantSwitch::state($site->fresh()));

            $this->fakeCms(health: ['enabled' => $wanted, 'revision' => 1, 'waiting' => 0]);
            app(SiteHealthChecker::class)->check($site->fresh());
            $this->assertSame($wanted ? AssistantState::On : AssistantState::Off, AssistantSwitch::state($site->fresh()));
        }

        // A click during the poll: its answer is about the state before.
        $site = $this->site('law', true);
        $loaded = $site->fresh();
        $this->fakeCms(['/configure' => Http::failedConnection()], ['enabled' => true, 'revision' => 2, 'waiting' => 0]);
        app(AssistantSwitch::class)->set($site, false);
        app(AssistantSwitch::class)->set($site->fresh(), true);
        app(SiteHealthChecker::class)->check($loaded);
        $this->assertSame(AssistantState::Failed, AssistantSwitch::state($site->fresh()));
    }

    public function test_the_signal_of_a_site_only_marks_that_site(): void
    {
        [$site, $other, $closed] = [$this->site('shop', true), $this->site('cafe', true), $this->site('law')];
        $body = (string) json_encode(self::contract('signal'));

        $this->signal($site, $body)->assertOk()->assertExactJson(['ok' => true]);
        $this->signal($closed, $body)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNotNull($site->fresh()->assistant_waiting_at);
        $this->assertNull($other->fresh()->assistant_waiting_at);
        $this->assertNull($closed->fresh()->assistant_waiting_at);

        $this->signal($other, (string) json_encode(['action' => 'assistant.waiting', 'request' => 'x']))->assertStatus(422);
        $this->signal($other, $body, secret: 'wrong')->assertUnauthorized();
        $this->signal($other, $body, timestamp: now()->timestamp - 61)->assertUnauthorized();
        $this->signal($other, $body, nonce: 'same-nonce-1')->assertOk();
        $this->signal($other, $body, nonce: 'same-nonce-1')->assertUnauthorized();
    }

    public function test_the_switch_is_not_offered_to_mcp_clients(): void
    {
        $routes = array_map(static fn ($tool): string => $tool->route(), RouteToolCatalog::tools());

        $this->assertSame([], array_filter($routes, static fn (string $route): bool => str_contains($route, 'assistant')));
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /** @param  array<string, mixed>|null  $health */
    private function site(string $slug = 'shop', bool $open = false, ?array $health = null): Site
    {
        $site = Site::factory()->create(['slug' => $slug, 'primary_domain' => $slug.'.test', 'status' => SiteStatus::Active]);
        $site->forceFill([
            'agent_secret_encrypted' => 'assistant-secret-'.$slug,
            'last_health_payload' => $health ?? ['deamon_version' => '2.0.5', 'site_requests' => self::contract('health.on')],
            'assistant_enabled' => $open, 'assistant_revision' => $open ? 2 : 0, 'assistant_pushed_revision' => $open ? 2 : null,
        ])->save();

        return $site;
    }

    private function markWaiting(Site $site): void
    {
        Site::query()->whereKey($site->id)->toBase()->update(['assistant_waiting_at' => now()->subMinute()]);
    }

    /**
     * @param  array<string, mixed>  $answers  path => response, over the contract's own
     * @param  array<string, mixed>|null  $health
     */
    private function fakeCms(array $answers = [], ?array $health = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($answers, $health) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($path === ControlPlaneAgentContract::HEALTH_PATH) {
                return Http::response(['deamon_version' => '2.0.5', 'queue_ok' => true, 'site_requests' => ['module_enabled' => true, 'assistant' => $health]]);
            }
            $path = substr($path, strlen(ControlPlaneAgentContract::SITE_ASSISTANT_PATH));
            $answer = $answers[$path] ?? ($path === '/configure' ? self::configured(...) : Http::response(self::contract('calls.'.ltrim($path, '/').'.answer')));

            return $answer instanceof \Closure ? $answer($request) : $answer;
        });
    }

    private static function configured(Request $request): mixed
    {
        $body = json_decode($request->body(), true);

        return Http::response(['ok' => true, 'assistant' => ['enabled' => $body['enabled'], 'revision' => $body['revision'], 'waiting' => 0]]);
    }

    /** @return list<bool> what the configure calls so far said */
    private function configures(): array
    {
        return Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/configure'))->map(static fn (array $pair): bool => json_decode($pair[0]->body(), true)['enabled'])->values()->all();
    }

    /** @return array<string, mixed> */
    private function lastConfigure(): array
    {
        return json_decode(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/configure'))->last()[0]->body(), true);
    }

    private function url(string $path, string $slug = 'shop'): string
    {
        return 'https://'.$slug.'.test'.ControlPlaneAgentContract::SITE_ASSISTANT_PATH.$path;
    }

    private function signed(Request $request): bool
    {
        return ControlPlaneAgentSignature::matches(self::SECRET, $request->header('X-Deamon-Timestamp')[0], $request->header('X-Deamon-Nonce')[0], $request->body(), $request->header('X-Deamon-Signature')[0]);
    }

    private function signal(Site $site, string $body, ?string $secret = null, ?int $timestamp = null, ?string $nonce = null): TestResponse
    {
        $headers = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body, $timestamp, $nonce)['headers'];

        return $this->call('POST', self::contract('signal_path'), server: $this->transformHeadersToServerVars($headers + ['X-Deamon-Site' => (string) $site->id, 'Content-Type' => 'application/json', 'Accept' => 'application/json']), content: $body);
    }

    private static function contract(string $key): mixed
    {
        static $contract = null;
        $contract ??= json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/site-assistant-contract.json'), true, flags: JSON_THROW_ON_ERROR);

        return data_get($contract, $key);
    }
}
