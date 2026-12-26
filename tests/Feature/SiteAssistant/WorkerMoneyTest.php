<?php

namespace Tests\Feature\SiteAssistant;

use App\Jobs\RunSiteAssistantJob;
use App\Models\AuditLog;
use App\Models\OpsNotification;
use App\Models\PlatformMailSetting;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use App\Models\User;
use App\Services\SiteAssistant\Worker\AssistantAlerts;
use App\Services\SiteAssistant\Worker\AssistantLedger;
use App\Services\SiteAssistant\Worker\AssistantModels;
use App\Services\SiteAssistant\Worker\AssistantPause;
use App\Services\SiteAssistant\Worker\AssistantWorker;
use App\Services\SiteAssistant\Worker\ModelUsage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/** Prices, limits, places and the job. */
class WorkerMoneyTest extends WorkerTestCase
{
    private const SONNET = 'claude-sonnet-5-6';

    public function test_prices_count_every_kind_of_token(): void
    {
        $usage = new ModelUsage(input: 1000, cacheWrite: 3000, cacheRead: 10000, output: 500, cacheWriteLong: 1000);
        // 1000×2 + 2000×2.5 + 1000×4 + 10000×0.1 + 500×10
        $this->assertSame(17_000, AssistantModels::costMicros(self::SONNET, $usage));
        $this->assertSame(34_000, AssistantModels::costMicros('claude-opus-5-6', $usage));
        // Haiku: 100 + 250 + 200 + 100 + 250, five times that for a prompt over 100,000 tokens (cached ones count).
        $this->assertSame(900, AssistantModels::costMicros('claude-haiku-5-5', $usage));
        $this->assertSame(5 * (100 + 1000), AssistantModels::costMicros('claude-haiku-5-5', new ModelUsage(1000, 0, 100_000, 0)));
        $this->assertSame(1000, AssistantModels::costMicros('claude-haiku-5-5', new ModelUsage(0, 0, 100_000, 0)));
        $this->assertSame(2200, AssistantModels::costMicros(self::SONNET, new ModelUsage(1000, 0, 0, 0, usOnly: true)));

        // The worst case is never below the real one.
        foreach (array_keys(AssistantModels::names()) as $model) {
            foreach ([[90_000, 0, 0], [0, 90_000, 0], [0, 0, 120_000], [1, 99_999, 1]] as [$input, $write, $read]) {
                $real = AssistantModels::costMicros($model, new ModelUsage($input, $write, $read, 8000, usOnly: true));
                $this->assertGreaterThanOrEqual($real, AssistantModels::worstMicros($model, $input + $write + $read, 8000));
            }
        }
        $this->expectException(InvalidArgumentException::class);
        AssistantModels::worstMicros('claude-unknown-9', 1, 1);
    }

    public function test_an_answer_without_usage_keeps_the_worst_case(): void
    {
        $answer = self::calls(['submit_draft', ['summary' => 'x']]);
        unset($answer['usage']['output_tokens']);
        $this->model = [$answer];
        $this->work();
        $run = $this->assertRun(SiteAssistantRun::SUBMITTED);
        $this->assertGreaterThan(80_000, $run->cost_micros);
        $this->assertSame(0, $run->output_tokens);
    }

    /** The booking of every call is at least what its prompt and answer could cost. */
    public function test_the_booking_is_made_before_the_call_and_covers_it(): void
    {
        $booked = [];
        $look = function (array $answer) use (&$booked): \Closure {
            return function (Request $request) use ($answer, &$booked): mixed {
                $booked[] = [SiteAssistantRun::query()->firstOrFail()->reserved_micros, strlen($request->body())];

                return Http::response($answer);
            };
        };
        $this->tools['list_services'] = self::toolAnswer(str_repeat('a', 20_000));
        $this->model = [$look(self::calls(['list_services'])), $look(self::calls(['submit_draft', ['summary' => 'x']]))];
        $this->work();

        // First: every byte of the request as a token. Then: the size the service named, plus the new bytes.
        $this->assertSame(AssistantModels::worstMicros(self::SONNET, $booked[0][1] + 2000, 8000), $booked[0][0]);
        $this->assertGreaterThan(AssistantModels::worstMicros(self::SONNET, 21_100 + 200 + 20_000, 8000), $booked[1][0]);
        $this->assertLessThan(AssistantModels::worstMicros(self::SONNET, 21_100 + 200 + 20_000 + 2600, 8000), $booked[1][0]);
    }

    /** Two workers read the same total; the second booking sees the first. */
    public function test_two_workers_cannot_pass_the_limit_together(): void
    {
        SiteAssistantSetting::query()->whereKey(1)->update(['monthly_cap_usd' => 1, 'site_cap_usd' => 1, 'request_cap_usd' => 1]);
        $ledger = app(AssistantLedger::class);
        $one = $ledger->start($this->site, self::REQUEST, self::SONNET, 'queue');
        $two = $ledger->start($this->makeSite('other'), self::REQUEST, self::SONNET, 'queue');

        $this->assertNull($ledger->reserve($one, 600_000));
        $this->assertSame(AssistantLedger::LIMIT_MONTH, $ledger->reserve($two, 400_001));
        $this->assertNull($ledger->reserve($two, 400_000));
        $this->assertSame(1_000_000, $ledger->spentMicros());
        // The first turned out cheaper: the room is back.
        $ledger->settle($one, 600_000, new ModelUsage(100_000, 0, 0, 0));
        $this->assertSame(600_000, $ledger->spentMicros());
        $this->assertNull($ledger->reserve($two, 400_000));
        $this->assertSame(AssistantLedger::LIMIT_MONTH, $ledger->reserve($one, 1));
    }

    public function test_no_setting_goes_above_fifty_dollars(): void
    {
        SiteAssistantSetting::query()->whereKey(1)->update(['monthly_cap_usd' => 900, 'site_cap_usd' => 900, 'request_cap_usd' => 900]);
        $ledger = app(AssistantLedger::class);
        $run = $ledger->start($this->site, self::REQUEST, self::SONNET, 'queue');
        $this->assertSame(AssistantLedger::LIMIT_MONTH, $ledger->reserve($run, 50_000_001));
        $this->assertNull($ledger->reserve($run, 50_000_000));
    }

    /** Counted over earlier runs, and asked before the request is taken from the site. */
    public function test_a_full_limit_takes_no_request(): void
    {
        $this->spend(900_000, request: self::REQUEST, month: '2026-01');
        $this->assertSame(AssistantLedger::LIMIT_REQUEST, $this->work()->reason);
        SiteAssistantRun::query()->delete();
        $this->spend(4_950_000);
        $this->assertSame(AssistantLedger::LIMIT_SITE, $this->work()->reason);
        // Another site still has room.
        $this->assertNull(app(AssistantLedger::class)->full($this->makeSite('other'), self::SONNET, self::REQUEST));
        SiteAssistantRun::query()->delete();
        $this->spend(49_950_000, site: (string) Str::ulid());
        $this->assertSame(AssistantLedger::LIMIT_MONTH, $this->work()->reason);

        Http::assertNothingSent();
    }

    /** The only claim without money: to give the request to the team. */
    public function test_a_full_month_or_site_hands_waiting_requests_over_without_the_model(): void
    {
        foreach ([AssistantLedger::LIMIT_MONTH => [49_950_000, (string) Str::ulid()], AssistantLedger::LIMIT_SITE => [4_950_000, null]] as $limit => [$micros, $site]) {
            SiteAssistantRun::query()->delete();
            $this->status = 'new';
            $this->spend($micros, site: $site);
            $this->job();
            $this->job();
            $run = SiteAssistantRun::query()->where('request', self::REQUEST)->sole();
            $this->assertSame([SiteAssistantRun::HANDED_OVER, $limit, 0, 0, 0], [$run->result, $run->reason, $run->model_calls, $run->tool_calls, $run->bookedMicros()]);
            $this->assertTrue($this->lastFinish()['hand_over']);
        }
        $this->assertSame(2, $this->signedCalls('/claim'));
        $this->assertSame([[], []], [$this->prompts, $this->toolCalls]);
        $this->assertSame(['limit_month', 'limit_site'], AuditLog::query()->orderBy('id')->get()->pluck('after.reason')->all());

        // A new month has its own limit.
        $this->travelTo(now('UTC')->addMonthNoOverflow()->startOfMonth()->addHours(5));
        $this->status = 'new';
        $this->model = [self::calls(['submit_draft', ['summary' => 'x']])];
        $this->job();
        $this->assertSame(SiteAssistantRun::SUBMITTED, SiteAssistantRun::query()->latest('started_at')->firstOrFail()->result);
    }

    public function test_no_request_is_handed_over_while_the_worker_may_not_work(): void
    {
        $this->spend(49_950_000, site: (string) Str::ulid());
        $worker = app(AssistantWorker::class);
        foreach ([['worker_enabled' => false], ['stopped' => true]] as $change) {
            SiteAssistantSetting::query()->whereKey(1)->update($change);
            $this->job();
            $this->assertFalse($worker->handOver($this->site, self::REQUEST, AssistantLedger::LIMIT_MONTH));
            SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => true, 'stopped' => false]);
        }
        config(['site_assistant.api_key' => null]);
        $this->job();
        config(['site_assistant.api_key' => self::KEY]);
        $this->site->newQuery()->whereKey($this->site->id)->update(['assistant_enabled' => false]);
        $this->job();
        $this->assertFalse($worker->handOver($this->site, self::REQUEST, AssistantLedger::LIMIT_MONTH));
        Http::assertNothingSent();
    }

    /** Busy, no balance, key refused: the request waits, nobody hands it over. */
    public function test_a_problem_of_the_model_service_is_no_full_limit(): void
    {
        foreach ([[429, 'rate_limit_error', '3000'], [529, 'overloaded_error', '3000'], [402, 'billing_error', ''], [401, 'authentication_error', '']] as [$status, $type, $wait]) {
            AssistantPause::lift();
            $this->status = 'new';
            $this->model = [Http::response(['error' => ['type' => $type]], $status, ['Retry-After' => $wait])];
            $this->job();
            $this->assertFalse($this->lastFinish()['hand_over']);
            $claims = $this->signedCalls('/claim');
            $this->job();
            $this->assertSame($claims, $this->signedCalls('/claim'));
        }
        $this->assertFalse(app(AssistantWorker::class)->handOver($this->site, self::REQUEST, 'overloaded'));
        $this->assertSame(0, SiteAssistantRun::query()->where('result', SiteAssistantRun::HANDED_OVER)->count());
    }

    public function test_hand_overs_leave_the_claims_of_the_day_alone(): void
    {
        $this->spend(49_950_000, site: (string) Str::ulid());
        $waiting = array_map(static fn (int $i): string => sprintf('01KD8Y3V5N7Q9S1T3W5X7Z%04d', $i), range(1, 30));
        $this->signed['/requests'] = function () use (&$waiting): mixed {
            return Http::response(['ok' => true, 'requests' => array_map(static fn (string $id): array => ['id' => $id, 'status' => 'new', 'claimed_until' => null], $waiting)]);
        };
        $this->signed['/finish'] = function () use (&$waiting): mixed {
            return Http::response(['ok' => true, 'request' => ['id' => array_shift($waiting), 'status' => 'team', 'handed_over' => true]]);
        };
        $this->job();
        $this->assertSame(3, $this->signedCalls('/claim'));
        foreach (range(1, 10) as $ignored) {
            $this->job();
        }
        $this->assertSame(20, $this->signedCalls('/claim'));
        $this->assertTrue(AssistantPause::holds($this->site));

        // The site says that its own limit is reached: not asked for the next one.
        SiteAssistantRun::query()->where('site_id', $this->site->id)->delete();
        AssistantPause::liftSite($this->site);
        $this->signed['/claim'] = Http::response(['ok' => false, 'error' => 'daily_limit'], 409);
        $this->job();
        $this->assertSame(21, $this->signedCalls('/claim'));
    }

    /** A request that used up its own limit goes the same way, and does not hold up the next one. */
    public function test_a_request_at_its_own_limit_is_handed_over_and_the_next_one_worked_on(): void
    {
        $old = '01KD8Y3V5N7Q9S1T3W5X7Z0001';
        $this->spend(900_000, request: $old);
        $this->signed['/requests'] = Http::response(['ok' => true, 'requests' => array_map(static fn (string $id): array => ['id' => $id, 'status' => 'new', 'claimed_until' => null], [$old, self::REQUEST])]);
        $this->model = [self::calls(['submit_draft', ['summary' => 'x']])];
        $this->signed['/finish'] = fn (): mixed => Http::response(['ok' => true, 'request' => ['id' => $old, 'status' => 'team', 'handed_over' => true]]);
        $this->job();
        $this->assertSame([SiteAssistantRun::HANDED_OVER], SiteAssistantRun::query()->where('request', $old)->where('reason', AssistantLedger::LIMIT_REQUEST)->pluck('result')->all());
        $this->assertSame([SiteAssistantRun::SUBMITTED], SiteAssistantRun::query()->where('request', self::REQUEST)->pluck('result')->all());
    }

    public function test_a_limit_reached_on_the_way_hands_the_request_over(): void
    {
        $expensive = self::answer([['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'list_services', 'input' => (object) []]], usage: ['input_tokens' => 420_000]);
        $this->model = [$expensive];
        $this->work();
        $this->assertRun(SiteAssistantRun::HANDED_OVER, AssistantLedger::LIMIT_REQUEST);
        $this->assertTrue($this->lastFinish()['hand_over']);
        $this->assertCount(1, $this->prompts);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    /** The site says the request did not go to the team: that is written down, told, and not tried again. */
    public function test_a_hand_over_the_site_refuses_is_not_taken_for_done(): void
    {
        $this->signed['/finish'] = Http::response(['ok' => true, 'request' => ['id' => self::REQUEST, 'status' => 'drafting', 'handed_over' => false]]);
        $this->model = [self::answer([['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'list_services', 'input' => (object) []]], usage: ['input_tokens' => 420_000])];
        $job = new RunSiteAssistantJob((string) $this->site->id);
        $this->app->call([$job, 'handle']);
        $this->assertRun(SiteAssistantRun::GAVE_BACK, AssistantLedger::LIMIT_REQUEST);
        $this->assertSame(['not_handed_over'], AuditLog::query()->get()->pluck('after.reason')->all());

        $this->app->call([$job, 'handle']);
        $this->assertSame(1, $this->signedCalls('/claim'));
        $this->assertCount(1, $this->prompts);
        $this->assertTrue(AssistantPause::holds($this->site));
    }

    /** What another run has only booked comes back; nobody is handed over or told because of it. */
    public function test_an_open_booking_of_another_run_is_waited_for(): void
    {
        SiteAssistantSetting::query()->whereKey(1)->update(['monthly_cap_usd' => 1]);
        $ledger = app(AssistantLedger::class);
        $other = $ledger->start($this->makeSite('other'), 'other', self::SONNET, 'queue');
        $this->assertNull($ledger->reserve($other, 900_000));
        $this->assertNull($ledger->full($this->site, self::SONNET, self::REQUEST));
        $this->job();
        $this->assertSame(0, $this->signedCalls('/claim'));
        $this->assertDatabaseCount('audit_logs', 0);

        // The same in the middle of a run: the booking appears between two calls.
        $ledger->release($other, 900_000);
        $this->tools['list_services'] = function () use ($ledger, $other): mixed {
            $ledger->reserve($other, 900_000);

            return self::toolAnswer('[]');
        };
        $this->model = [self::calls(['list_services'])];
        $this->job();
        $this->assertSame([SiteAssistantRun::GAVE_BACK, 'budget_booked'], array_values(SiteAssistantRun::query()->where('request', self::REQUEST)->sole()->only(['result', 'reason'])));
        $this->assertFalse($this->lastFinish()['hand_over']);
        $this->assertDatabaseCount('audit_logs', 0);

        // A run that died never gives its booking back.
        $this->travel(AssistantLedger::RUN_SECONDS + 1)->seconds();
        $this->assertSame(AssistantLedger::LIMIT_MONTH, $ledger->full($this->site, self::SONNET, self::REQUEST));
    }

    /** A mail that did not get away is tried again after a while; one that did is not. */
    public function test_a_mail_that_could_not_be_queued_is_tried_again(): void
    {
        User::factory()->create(['email' => 'team@plane.test']);
        $mails = static fn (): int => OpsNotification::query()->count();
        $tell = function (): void {
            app(AssistantAlerts::class)->limit($this->site, AssistantLedger::LIMIT_MONTH);
        };
        // Mail is not set up yet.
        $tell();
        PlatformMailSetting::query()->updateOrCreate(['id' => 1], ['enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'username' => 'u', 'password' => 'p', 'from_address' => 'plane@plane.test']);
        $tell();
        $this->assertSame(0, $mails());

        // The next try breaks.
        $this->travel(16)->minutes();
        $broken = true;
        OpsNotification::creating(static function () use (&$broken): void {
            if ($broken) {
                throw new RuntimeException('no mail');
            }
        });
        $tell();
        $broken = false;
        $tell();
        $this->assertSame(0, $mails());

        $this->travel(16)->minutes();
        $tell();
        $sent = $mails();
        $this->assertGreaterThan(0, $sent);
        $this->travel(16)->minutes();
        $tell();
        $this->assertSame($sent, $mails());
        // The audit has it once.
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_a_run_does_not_spend_into_the_next_month(): void
    {
        $this->travelTo('2027-01-31 23:59:00 UTC');
        $this->tools['list_services'] = function (): mixed {
            $this->travel(2)->minutes();

            return self::toolAnswer('[]');
        };
        $this->model = [self::calls(['list_services'])];
        $this->work();
        $this->assertSame('2027-01', $this->assertRun(SiteAssistantRun::GAVE_BACK, AssistantLedger::MONTH_OVER)->month);
    }

    public function test_one_run_per_site_and_two_in_all(): void
    {
        $ledger = app(AssistantLedger::class);
        $first = $ledger->start($this->site, self::REQUEST, self::SONNET, 'queue');
        $this->assertSame('busy', $this->work()->reason);
        $this->assertNotNull($ledger->start($this->makeSite('two'), self::REQUEST, self::SONNET, 'queue'));
        $this->assertNull($ledger->start($this->makeSite('three'), self::REQUEST, self::SONNET, 'queue'));
        Http::assertNothingSent();

        // A run that died frees its place and keeps its money.
        $ledger->reserve($first, 300_000);
        $this->travel(AssistantLedger::RUN_SECONDS + 1)->seconds();
        $this->assertSame(SiteAssistantRun::DIED, $first->refresh()->outcome());
        $this->assertNotNull($ledger->start($this->site, self::REQUEST, self::SONNET, 'queue'));
        $this->assertSame(SiteAssistantRun::DIED, $first->refresh()->result);
        $this->assertSame(300_000, $ledger->spentMicros());
        // A late word of the dead run changes nothing.
        $ledger->finish($first, SiteAssistantRun::SUBMITTED, null);
        $this->assertSame(SiteAssistantRun::DIED, $first->result);
    }

    public function test_the_dispatch_and_the_job_take_the_waiting_request(): void
    {
        RunSiteAssistantJob::dispatchWaiting();
        Queue::assertPushedOn('assistant', RunSiteAssistantJob::class);
        Queue::assertCount(1);

        $this->model = [self::calls(['submit_draft', ['summary' => 'x']])];
        $this->app->call([new RunSiteAssistantJob((string) $this->site->id), 'handle']);
        $this->assertRun(SiteAssistantRun::SUBMITTED);
        // Nothing left: the mark goes with the next look.
        $this->app->call([new RunSiteAssistantJob((string) $this->site->id), 'handle']);
        $this->assertNull($this->site->refresh()->assistant_waiting_at);
        $this->assertDatabaseCount('site_assistant_runs', 1);
    }

    public function test_nothing_is_dispatched_while_off_or_resting(): void
    {
        $job = new RunSiteAssistantJob((string) $this->site->id);
        SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => false]);
        RunSiteAssistantJob::dispatchWaiting();
        $this->app->call([$job, 'handle']);
        SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => true]);
        AssistantPause::all('overloaded', 600);
        RunSiteAssistantJob::dispatchWaiting();
        $this->app->call([$job, 'handle']);
        AssistantPause::lift();
        AssistantPause::site($this->site);
        RunSiteAssistantJob::dispatchWaiting();
        $this->app->call([$job, 'handle']);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    /** The queue leaves such a site out by itself. */
    public function test_a_site_that_gives_no_claim_or_answer_is_not_asked_every_minute(): void
    {
        foreach (['/claim' => Http::response(['ok' => false, 'error' => 'daily_limit'], 409), '/requests' => Http::response('', 500)] as $path => $answer) {
            $this->signed = [$path => $answer];
            $this->app->call([new RunSiteAssistantJob((string) $this->site->id), 'handle']);
            RunSiteAssistantJob::dispatchWaiting();
            Queue::assertNothingPushed();
            $this->site->newQuery()->whereKey($this->site->id)->update(['assistant_retry_at' => null, 'assistant_misses' => 0]);
        }
    }

    /** Nobody knows what became of the hand-over: the team is told. */
    public function test_a_hand_over_without_an_answer_is_told(): void
    {
        $this->signed['/finish'] = Http::response('', 500);
        $this->model = [self::answer([], 'refusal')];
        $this->work();
        $this->assertRun(SiteAssistantRun::LOST, 'refusal');
        $this->assertSame(['not_handed_over'], AuditLog::query()->get()->pluck('after.reason')->all());
    }

    private function job(): void
    {
        $this->app->call([new RunSiteAssistantJob((string) $this->site->id), 'handle']);
    }

    private function spend(int $micros, ?string $request = null, ?string $month = null, ?string $site = null): void
    {
        SiteAssistantRun::query()->create([
            'site_id' => $site ?? $this->site->id, 'request' => $request ?? 'other', 'source' => 'queue', 'model' => self::SONNET, 'instructions' => 'x', 'state' => SiteAssistantRun::DONE,
            'month' => $month ?? AssistantLedger::month(), 'cost_micros' => $micros, 'result' => SiteAssistantRun::SUBMITTED, 'started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
        ]);
    }
}
