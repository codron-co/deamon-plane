<?php

namespace Tests\Feature\SeoPro;

use App\Models\SeoProCall;
use App\Models\SeoProProvider;
use App\Models\Site;
use App\Services\SeoPro\SeoProLedger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Ranks through the provider's queue, and the two pools of credits. */
class RankQueueTest extends SeoProTestCase
{
    private const GET = self::TASK_GET.self::TASK_ID;

    private Site $firma;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        // Some tests run for hours; the credits must not start again meanwhile.
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(1, 0));
        $this->configure();
        $this->firma = $this->customer(credits: 10, live: 5);
        $this->id = (string) Str::uuid();
        $this->api[self::TASK_POST] = $this->task();
        $this->api[self::GET] = $this->task(40602);
    }

    /** @param  array<string, mixed>  $extra */
    private function queued(array $extra = []): TestResponse
    {
        return $this->rank($this->firma, $extra + ['request_id' => $this->id, 'speed' => 'queued']);
    }

    /** @return array{int, int} credits used: general, live */
    private function used(): array
    {
        $ledger = app(SeoProLedger::class);

        return [$ledger->used($this->firma), $ledger->used($this->firma, SeoProLedger::LIVE)];
    }

    public function test_a_queued_rank_is_posted_once_and_answers_like_a_live_one(): void
    {
        $this->queued()->assertOk()->assertExactJson(['ok' => true, 'state' => 'queued', 'retry_after' => 120, 'credits' => ['limit' => 10, 'used' => 1], 'pool' => 'general']);
        $this->assertSame(['queued', self::TASK_ID, 'rank_queued', 1, 6600], [$this->lastCall()->state, $this->lastCall()->task_id, $this->lastCall()->kind, $this->lastCall()->credits, $this->lastCall()->cost_micros]);

        $this->travel(121)->seconds();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->travel(40)->minutes();
        // "Task handed" is waiting as well; the next question comes later the longer it takes.
        $this->api[self::GET] = $this->task(40601);
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('retry_after', 900);

        $this->travel(15)->minutes();
        $result = $this->data([$this->organic(1, 'https://rakip.com/'), $this->organic(2, 'https://www.firma.com.tr/silo')], 0.0066, ['item_types' => ['organic', 'images']]);
        $this->api[self::GET] = $result;
        $this->api[self::RANK] = $result;
        $answer = $this->queued()->assertOk()->assertJsonMissingPath('state')->assertJsonPath('position', 2)->assertJsonPath('pool', 'general')->assertJsonPath('credits', ['limit' => 10, 'used' => 1]);
        $live = $this->rank($this->firma, ['speed' => 'live'])->assertOk()->assertJsonPath('pool', 'live')->assertJsonPath('credits', ['limit' => 5, 'used' => 1]);
        $this->assertSame(collect($live->json())->except(['pool', 'credits'])->all(), collect($answer->json())->except(['pool', 'credits'])->all());

        // The stored answer, without another question.
        $asked = count($this->sent(self::GET));
        $this->assertSame($answer->getContent(), $this->queued()->assertOk()->getContent());
        $this->assertCount($asked, $this->sent(self::GET));
        $this->assertCount(1, $this->sent(self::TASK_POST));
        $this->assertSame([1, 1], $this->used());
        // Charged when posted; the price task_get repeats is not booked again.
        $this->assertSame(6600, SeoProCall::query()->where('kind', 'rank_queued')->sole()->cost_micros);

        $task = $this->sent(self::TASK_POST)[0][0];
        $this->assertSame(1, $task['priority']);
        unset($task['priority']);
        $this->assertSame($this->sent(self::RANK)[0][0], $task);
        $this->assertSame(100, $task['depth']);
    }

    public function test_the_same_request_at_once_opens_one_task(): void
    {
        $inside = null;
        $this->api[self::TASK_POST] = function () use (&$inside) {
            $inside = $this->queued();

            return Http::response($this->task());
        };
        $this->queued()->assertOk()->assertJsonPath('state', 'queued');
        $this->assertError($inside, 429, 'rate_limited');
        $this->assertCount(1, $this->sent(self::TASK_POST));

        // Two that ask for the result at once: one goes to the provider, the other keeps waiting.
        $asked = null;
        $this->api[self::GET] = function () use (&$asked) {
            $asked = $this->queued();

            return Http::response($this->data());
        };
        $this->queued()->assertOk()->assertJsonPath('position', null)->assertJsonPath('credits.used', 1);
        $asked->assertOk()->assertJsonPath('state', 'queued');
        $this->assertCount(1, $this->sent(self::GET));
    }

    public function test_a_waiting_task_holds_no_place_and_outlives_a_dead_call(): void
    {
        config(['seo_pro.concurrent_calls_per_site' => 1, 'seo_pro.concurrent_calls' => 1]);
        foreach (range(1, 4) as $i) {
            $this->queued(['request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('credits.used', $i);
        }
        $this->travel(SeoProLedger::RUN_SECONDS + 1)->seconds();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame([4, 0], $this->used());

        // No free place just now: it goes on waiting instead of failing.
        $this->queued()->assertOk();
        $inside = null;
        $this->api[self::RANK] = function () use (&$inside) {
            $inside = $this->queued();

            return Http::response($this->data());
        };
        $this->rank($this->firma)->assertOk();
        $inside->assertOk()->assertJsonPath('state', 'queued');
        $this->assertSame([], $this->sent(self::GET));
    }

    public function test_a_failed_task_gives_the_credit_back_and_the_id_opens_a_new_one(): void
    {
        foreach ([40103, 40101, 40401] as $code) {
            $this->queued()->assertOk()->assertJsonPath('credits.used', 1);
            $this->api[self::GET] = $this->task($code);
            $this->assertError($this->queued(), 502, 'provider_error');
            $this->assertSame([0, 0], $this->used());
            // The provider took its money for the post.
            $this->assertSame(['released', 6600, 'dataforseo_'.$code], [$this->lastCall()->state, $this->lastCall()->cost_micros, SeoProProvider::named('dataforseo')->last_error]);
        }
        $this->api[self::GET] = $this->data();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->assertCount(4, $this->sent(self::TASK_POST));
        $this->queued()->assertOk()->assertJsonPath('position', null);
        $this->assertNull(SeoProProvider::named('dataforseo')->last_error);
    }

    public function test_trouble_on_the_way_to_the_result_does_not_lose_a_paid_task(): void
    {
        $this->queued()->assertOk();
        foreach ([
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            fn () => Http::response('', 500),
            fn () => Http::response('<html>'),
            fn () => Http::response(['error' => 'x'], 401),
            $this->task(50000),
            ['status_code' => 40202, 'tasks' => null],
            ['status_code' => 40602, 'tasks' => null],
            ['status_code' => 20000, 'tasks' => []],
        ] as $answer) {
            $this->api[self::GET] = $answer;
            $this->travel(31)->seconds();
            $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        }
        // The one without an answer is not recorded.
        $this->assertCount(7, $this->sent(self::GET));

        // Switched off meanwhile: no new task, but the paid one is still collected.
        SeoProProvider::query()->whereKey('dataforseo')->update(['enabled' => false]);
        $this->api[self::GET] = $this->data([$this->organic(3, 'https://firma.com.tr/')]);
        $this->travel(31)->seconds();
        $this->queued()->assertOk()->assertJsonPath('position', 3);
        $this->assertError($this->queued(['request_id' => (string) Str::uuid()]), 409, 'not_configured');
        $this->assertCount(1, $this->sent(self::TASK_POST));
    }

    public function test_after_six_hours_without_a_result_the_credit_is_back(): void
    {
        $this->queued()->assertOk();
        $this->travel(SeoProLedger::QUEUE_HOURS * 60 - 1)->minutes();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->travel(2)->minutes();
        $this->assertError($this->queued(), 502, 'provider_error');
        $this->assertCount(2, $this->sent(self::GET));
        $this->assertSame(['released', [0, 0]], [$this->lastCall()->state, $this->used()]);
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->assertCount(2, $this->sent(self::TASK_POST));
    }

    public function test_a_result_that_is_there_after_six_hours_is_not_paid_twice(): void
    {
        $this->queued()->assertOk();
        $this->travel(SeoProLedger::QUEUE_HOURS + 1)->hours();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame([1, 0], $this->used());

        // Trouble on the way says nothing about the result, and the questions stay spaced out.
        $this->api[self::GET] = fn () => Http::response('', 500);
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->api[self::GET] = $this->data([$this->organic(2, 'https://firma.com.tr/')]);
        $this->queued()->assertOk()->assertJsonPath('state', 'queued');
        $this->assertCount(1, $this->sent(self::GET));

        $this->travel(31)->seconds();
        $this->queued()->assertOk()->assertJsonPath('position', 2)->assertJsonPath('credits.used', 1);
        $this->queued()->assertOk()->assertJsonPath('position', 2)->assertJsonPath('credits.used', 1);
        $this->assertCount(1, $this->sent(self::TASK_POST));
        $this->assertSame(1, SeoProCall::query()->count());
    }

    public function test_after_a_day_a_task_is_given_up_whatever_the_provider_says(): void
    {
        $this->queued()->assertOk();
        $this->api[self::GET] = fn () => Http::response('', 500);
        $this->travel(SeoProLedger::KEEP_HOURS * 60 - 1)->minutes();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);

        // The id is free again, also when the clean-up has not run yet.
        $this->travel(2)->minutes();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued')->assertJsonPath('credits.used', 1);
        $this->assertCount(2, $this->sent(self::TASK_POST));
        $this->assertSame(['released', 'queued'], SeoProCall::query()->orderBy('id')->pluck('state')->all());

        // Nobody asks any more: the hourly clean-up closes the row.
        $this->travel(SeoProLedger::KEEP_HOURS + 1)->hours();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame(['released', null, null, [0, 0]], [$this->lastCall()->state, $this->lastCall()->answer, $this->lastCall()->request_id, $this->used()]);
    }

    public function test_a_post_that_fails_costs_no_credit(): void
    {
        foreach ([
            [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 6600],
            [fn () => throw new ConnectionException('cURL error 7: Failed to connect'), 0],
            [$this->task(40501, 0.0), 0],
            // Accepted, but without an id nobody can fetch it.
            [['status_code' => 20000, 'cost' => 0.0066, 'tasks' => [['status_code' => 20100]]], 6600],
            // "Ok" is not "task created".
            [$this->task(20000, 0.0), 0],
        ] as [$answer, $cost]) {
            $this->api[self::TASK_POST] = $answer;
            $this->assertError($this->queued(), 502, 'provider_error');
            $this->assertSame(['released', $cost], [$this->lastCall()->state, $this->lastCall()->cost_micros]);
            $this->assertSame([0, 0], $this->used());
        }
        $this->api[self::TASK_POST] = $this->task(cost: null);
        $this->queued()->assertOk();
        $this->assertSame(6600, $this->lastCall()->cost_micros);
    }

    public function test_an_id_belongs_to_one_speed_and_the_old_body_is_live_from_the_general_pool(): void
    {
        $this->api[self::RANK] = $this->data();
        $this->queued()->assertOk();
        $this->assertError($this->rank($this->firma, ['request_id' => $this->id, 'speed' => 'live']), 422, 'validation_failed');
        $this->assertError($this->rank($this->firma, ['request_id' => $this->id]), 422, 'validation_failed');
        foreach ([null, 'fast', 1] as $bad) {
            $this->assertError($this->rank($this->firma, ['speed' => $bad]), 422, 'validation_failed');
        }

        // The same measurement either way; the pool is the one that paid for it.
        $old = (string) Str::uuid();
        $this->rank($this->firma, ['request_id' => $old])->assertOk()->assertJsonPath('pool', 'general')->assertJsonPath('credits', ['limit' => 10, 'used' => 2]);
        $this->rank($this->firma, ['request_id' => $old, 'speed' => 'live'])->assertOk()->assertJsonPath('pool', 'general')->assertJsonPath('credits', ['limit' => 10, 'used' => 2]);
        $new = (string) Str::uuid();
        $this->rank($this->firma, ['request_id' => $new, 'speed' => 'live'])->assertOk()->assertJsonPath('pool', 'live')->assertJsonPath('credits', ['limit' => 5, 'used' => 1]);
        $this->rank($this->firma, ['request_id' => $new])->assertOk()->assertJsonPath('pool', 'live')->assertJsonPath('credits', ['limit' => 5, 'used' => 1]);
        $this->assertCount(2, $this->sent(self::RANK));
        $this->assertSame([2, 1], $this->used());
    }

    public function test_the_rhythm_of_the_cms_fits(): void
    {
        // A slice: 40 keywords in a row, all within one minute, then the status.
        config(['seo_pro.concurrent_calls_per_site' => 1]);
        $site = $this->customer('ritim', 'ritim.com.tr');
        $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 40));
        $ask = fn (string $id): TestResponse => $this->rank($site, ['request_id' => $id, 'speed' => 'queued']);
        // Asked after 1, 5 and then every 15 minutes; both the wait and the credits stay as they are.
        foreach ([0, 60, 300, 900, 900] as $seconds) {
            $this->travel($seconds)->seconds();
            foreach ($ids as $id) {
                $answer = $ask($id)->assertOk()->assertJsonPath('state', 'queued');
                $this->assertIsInt($answer->json('retry_after'));
            }
            $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('credits.used', 40);
        }
        $this->assertCount(40, $this->sent(self::TASK_POST));

        // Ready shortly before the end; the stored answer is there for the rest of the day.
        $this->travel(5)->hours();
        $this->api[self::GET] = $this->data([$this->organic(4, 'https://ritim.com.tr/')]);
        $ask($ids[0])->assertOk()->assertJsonPath('position', 4);
        $this->travel(17)->hours();
        $ask($ids[0])->assertOk()->assertJsonPath('position', 4)->assertJsonPath('credits.used', 40);
    }

    public function test_neither_pool_stands_in_for_the_other(): void
    {
        $this->api[self::RANK] = $this->data();
        $noLive = $this->customer('kuyruk', 'kuyruk.com.tr', credits: 2, live: 0);
        $this->assertError($this->rank($noLive, ['speed' => 'live']), 402, 'credits_exhausted');
        // A CMS that does not know the speeds goes on as before.
        $this->rank($noLive)->assertOk()->assertJsonPath('pool', 'general')->assertJsonPath('credits', ['limit' => 2, 'used' => 1]);
        $this->rank($noLive, ['speed' => 'queued'])->assertOk();
        $this->assertError($this->rank($noLive, ['speed' => 'queued']), 402, 'credits_exhausted');
        $this->assertError($this->rank($noLive), 402, 'credits_exhausted');

        $onlyLive = $this->customer('hizli', 'hizli.com.tr', credits: 0, live: null);
        $this->rank($onlyLive, ['speed' => 'live'])->assertOk()->assertJsonPath('credits', ['limit' => null, 'used' => 1]);
        $this->assertError($this->rank($onlyLive, ['speed' => 'queued']), 402, 'credits_exhausted');
        $this->cms('GET', '/status', $onlyLive)->assertJsonPath('credits.used', 0)->assertJsonPath('live_credits.used', 1)->assertJsonPath('live_credits.limit', null);
    }

    public function test_the_credits_per_measurement_come_from_the_config(): void
    {
        config(['seo_pro.credits.rank' => 2, 'seo_pro.credits.rank_queued' => 3]);
        $this->api[self::RANK] = $this->data();
        $this->rank($this->firma, ['speed' => 'live'])->assertOk()->assertJsonPath('credits.used', 2);
        $this->queued()->assertOk()->assertJsonPath('credits.used', 3);
        $this->rank($this->firma)->assertOk()->assertJsonPath('credits.used', 5);
        $this->cms('GET', '/status', $this->firma)->assertJsonPath('costs.rank', 2)->assertJsonPath('costs.rank_queued', 3);
        $month = app(SeoProLedger::class)->month()[0];
        $this->assertSame([5, 2], [$month['credits'], $month['live_credits']]);
    }

    public function test_an_empty_account_reads_as_not_open_yet_for_an_hour(): void
    {
        $this->api[self::TASK_POST] = $this->task(40210, 0.0);
        $this->assertError($this->queued(), 502, 'provider_error');
        $this->cms('GET', '/status', $this->firma)->assertJsonPath('providers.keywords', false)->assertJsonPath('providers.pagespeed', true);
        $this->assertError($this->queued(), 409, 'not_configured');
        $this->api[self::TASK_POST] = $this->task();
        $this->travel(61)->minutes();
        $this->queued()->assertOk()->assertJsonPath('state', 'queued');
        $this->cms('GET', '/status', $this->firma)->assertJsonPath('providers.keywords', true);
    }

    public function test_a_result_that_quotes_the_key_goes_nowhere(): void
    {
        $this->queued()->assertOk();
        $this->api[self::GET] = $this->data([$this->organic(1, 'https://x.com/', 'key fake-dataforseo-secret')]);
        $this->assertError($this->queued(), 502, 'provider_error');
        $this->assertSame([0, 0], $this->used());
        $this->assertNoSecret((string) json_encode(SeoProCall::query()->toBase()->get()));
    }
}
