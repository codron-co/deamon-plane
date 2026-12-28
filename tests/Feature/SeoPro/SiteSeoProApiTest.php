<?php

namespace Tests\Feature\SeoPro;

use App\Models\SeoProCall;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use App\Services\SeoPro\SeoProLedger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Gate, credits, money, repeated calls and isolation. */
class SiteSeoProApiTest extends SeoProTestCase
{
    public function test_only_the_signed_site_with_the_add_on_gets_in(): void
    {
        $this->configure();
        $site = $this->customer();
        $this->assertSame('unauthorized', $this->cms('GET', '/status', $site, null, 'wrong-secret')->assertUnauthorized()->json('error'));
        $this->assertSame('unauthorized', $this->cms('POST', '/rank', $site, ['keyword' => 'x'], 'wrong-secret')->assertUnauthorized()->json('error'));

        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.com.tr', 'agent_secret_encrypted' => 'other-secret']);
        $this->agree($other);
        $this->assertError($this->cms('GET', '/status', $other), 403, 'addon_required');
        $this->assertError($this->rank($other), 403, 'addon_required');
        $this->assertSame(0, SeoProCall::query()->count());
    }

    public function test_status_names_only_what_works(): void
    {
        $site = $this->customer();
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 30));
        $this->cms('GET', '/status', $site)->assertOk()->assertExactJson([
            'ok' => true,
            'providers' => ['keywords' => false, 'maps' => false, 'backlinks' => false, 'pagespeed' => false, 'ai' => []],
            'credits' => ['limit' => 500, 'used' => 0, 'resets_at' => '2027-01-01T00:00:00+03:00'],
            'live_credits' => ['limit' => 500, 'used' => 0, 'resets_at' => '2027-01-01T00:00:00+03:00'],
            'costs' => ['keywords' => 5, 'rank' => 1, 'rank_queued' => 1, 'backlinks' => 10, 'map_point' => 1, 'ai_answer' => 3, 'pagespeed' => 0],
        ]);

        $this->configure();
        SeoProProvider::query()->whereKey('gemini')->update(['enabled' => false]);
        $answer = $this->cms('GET', '/status', $site)->assertOk();
        $answer->assertJsonPath('providers', ['keywords' => true, 'maps' => true, 'backlinks' => true, 'pagespeed' => true, 'ai' => ['openai', 'anthropic', 'perplexity']]);
        $this->assertNoSecret((string) $answer->getContent());

        // A cap of 0 leaves the free one.
        SeoProSetting::query()->whereKey(1)->update(['daily_cap_usd' => 0]);
        $this->cms('GET', '/status', $site)->assertJsonPath('providers', ['keywords' => false, 'maps' => false, 'backlinks' => false, 'pagespeed' => true, 'ai' => []]);
        $this->assertError($this->rank($site), 409, 'not_configured');
        $this->assertError($this->cms('GET', '/status', $site, ['x' => 1]), 422, 'validation_failed');
    }

    public function test_bad_bodies_are_refused_before_anything_is_spent(): void
    {
        $this->configure();
        $site = $this->customer();
        $id = (string) Str::uuid();
        $point = ['request_id' => $id, 'keyword' => 'silo', 'lat' => 37.0, 'lng' => 35.3, 'zoom' => 13, 'place_id' => null, 'name' => 'Firma'];
        $cases = [
            ['/rank', ['keyword' => 'x', 'device' => 'desktop']],
            ['/rank', ['request_id' => 'nope', 'keyword' => 'x', 'device' => 'desktop']],
            ['/rank', ['request_id' => $id, 'keyword' => 'x', 'device' => 'tablet']],
            ['/rank', ['request_id' => $id, 'keyword' => str_repeat('x', 121), 'device' => 'desktop']],
            ['/rank', ['request_id' => $id, 'keyword' => 'site:rakip.com', 'device' => 'desktop']],
            ['/rank', ['request_id' => $id, 'keyword' => 'x', 'device' => 'desktop', 'host' => 'rakip.com']],
            ['/keywords', ['request_id' => $id, 'seeds' => [], 'limit' => 10]],
            ['/keywords', ['request_id' => $id, 'seeds' => ['a', 'b', 'c', 'd', 'e', 'f'], 'limit' => 10]],
            ['/keywords', ['request_id' => $id, 'seeds' => ['a'], 'limit' => 201]],
            ['/keywords', ['request_id' => $id, 'seeds' => [['a']], 'limit' => 10]],
            ['/backlinks', ['request_id' => $id, 'limit' => 0]],
            ['/backlinks', ['request_id' => $id, 'limit' => 5, 'target' => 'rakip.com']],
            ['/map-point', ['name' => null] + $point],
            ['/map-point', ['lat' => 91] + $point],
            ['/map-point', ['zoom' => 18] + $point],
            ['/ai-answer', ['request_id' => $id, 'engine' => 'grok', 'question' => 'x']],
            ['/ai-answer', ['request_id' => $id, 'engine' => 'openai', 'question' => str_repeat('x', 301)]],
            ['/pagespeed', ['request_id' => $id, 'url' => 'http://firma.com.tr/', 'strategy' => 'mobile']],
        ];
        foreach ($cases as [$uri, $body]) {
            $this->assertError($this->cms('POST', $uri, $site, $body), 422, 'validation_failed');
        }
        $this->assertError($this->cms('POST', '/rank', $site, 'not json'), 422, 'validation_failed');
        $this->assertError($this->cms('POST', '/rank?host=rakip.com', $site, ['request_id' => $id, 'keyword' => 'x', 'device' => 'desktop']), 422, 'validation_failed');
        Http::assertNothingSent();
        $this->assertSame(0, SeoProCall::query()->count());
    }

    public function test_an_unknown_or_switched_off_provider_is_not_configured(): void
    {
        $site = $this->customer();
        $this->assertError($this->rank($site), 409, 'not_configured');
        $this->configure();
        SeoProProvider::query()->whereKey('openai')->update(['enabled' => false]);
        $this->assertError($this->cms('POST', '/ai-answer', $site, ['request_id' => (string) Str::uuid(), 'engine' => 'openai', 'question' => 'En iyi silo?']), 409, 'not_configured');
        Http::assertNothingSent();
    }

    public function test_the_same_request_is_answered_from_the_store_and_charged_once(): void
    {
        $this->configure();
        $site = $this->customer();
        $this->api[self::RANK] = $this->data([$this->organic(1, 'https://firma.com.tr/')], 0.02);
        $id = (string) Str::uuid();

        $first = $this->rank($site, ['request_id' => $id])->assertOk()->assertJsonPath('position', 1)->assertJsonPath('credits', ['limit' => 500, 'used' => 1]);
        $this->travel(5)->minutes();
        $second = $this->rank($site, ['request_id' => strtoupper($id)])->assertOk();
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertCount(1, $this->sent(self::RANK));
        $this->assertSame([1, 20000, 'settled'], [$this->lastCall()->credits, $this->lastCall()->cost_micros, $this->lastCall()->state]);

        // Same id, other question; also on another endpoint.
        $this->assertError($this->rank($site, ['request_id' => $id, 'device' => 'mobile']), 422, 'validation_failed');
        $this->assertError($this->cms('POST', '/backlinks', $site, ['request_id' => $id, 'limit' => 5]), 422, 'validation_failed');

        // Another site may use the same id and gets its own answer.
        $other = $this->customer('baska', 'baska.com.tr');
        $this->rank($other, ['request_id' => $id])->assertOk()->assertJsonPath('position', null);
        $this->assertCount(2, $this->sent(self::RANK));

        // After a day the id is free, also when the pruning did not run.
        $this->travel(25)->hours();
        $this->rank($site, ['request_id' => $id])->assertOk();
        $this->assertCount(3, $this->sent(self::RANK));
    }

    public function test_a_stored_answer_survives_a_provider_switched_off_and_empty_credits(): void
    {
        $this->configure();
        $site = $this->customer(credits: 1);
        $this->api[self::RANK] = $this->data();
        $id = (string) Str::uuid();
        $this->rank($site, ['request_id' => $id])->assertOk();
        SeoProProvider::query()->update(['enabled' => false]);
        $this->rank($site, ['request_id' => $id])->assertOk()->assertJsonPath('credits.used', 1);
        $this->assertCount(1, $this->sent(self::RANK));
    }

    public function test_two_calls_at_once_cannot_share_the_last_credit_or_the_same_id(): void
    {
        $this->configure();
        $site = $this->customer(credits: 1);
        $id = (string) Str::uuid();
        $inside = [];
        // While the provider works, the site asks again: the same id, and a new one.
        $this->api[self::RANK] = function () use ($site, $id, &$inside) {
            $inside[] = $this->rank($site, ['request_id' => $id]);
            $inside[] = $this->rank($site);

            return Http::response($this->data());
        };
        $this->rank($site, ['request_id' => $id])->assertOk()->assertJsonPath('credits.used', 1);

        $this->assertError($inside[0], 429, 'rate_limited');
        $inside[0]->assertHeader('Retry-After');
        $this->assertError($inside[1], 402, 'credits_exhausted');
        $this->assertCount(1, $this->sent(self::RANK));
    }

    public function test_only_a_few_measurements_run_at_once(): void
    {
        config(['seo_pro.concurrent_calls_per_site' => 1]);
        $this->configure();
        $site = $this->customer();
        $inside = null;
        $this->api[self::RANK] = function () use ($site, &$inside) {
            $inside ??= $this->rank($site);

            return Http::response($this->data());
        };
        $this->rank($site)->assertOk();
        $this->assertError($inside, 429, 'rate_limited');
        // The place is free again.
        $this->rank($site)->assertOk();
    }

    public function test_the_monthly_credits_are_a_hard_limit_and_start_again(): void
    {
        $this->configure();
        $site = $this->customer(credits: 2);
        $this->api[self::RANK] = $this->data();
        // One second before midnight in Istanbul on the last day of the month.
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(23, 59, 0));
        $this->rank($site)->assertOk();
        $this->rank($site)->assertOk()->assertJsonPath('credits', ['limit' => 2, 'used' => 2]);
        $this->assertError($this->rank($site), 402, 'credits_exhausted');
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(0, 0, 5));
        $this->rank($site)->assertOk()->assertJsonPath('credits.used', 1);
    }

    public function test_without_named_credits_there_are_none_and_null_is_unlimited(): void
    {
        $this->configure();
        // No agreement at all: the gate lets it in, the credits do not.
        $free = $this->site(['slug' => 'free', 'primary_domain' => 'free.com.tr', 'agent_secret_encrypted' => 'free-secret']);
        $this->served['free.com.tr'] = 'free-secret';
        $this->cms('GET', '/status', $free)->assertOk()->assertJsonPath('credits.limit', 0);
        $this->assertError($this->rank($free), 402, 'credits_exhausted');
        $this->assertError($this->cms('POST', '/pagespeed', $free, ['request_id' => (string) Str::uuid(), 'url' => 'https://free.com.tr/', 'strategy' => 'mobile']), 402, 'credits_exhausted');

        $this->api[self::RANK] = $this->data();
        $this->rank($this->customer(credits: null))->assertOk()->assertJsonPath('credits', ['limit' => null, 'used' => 1]);
    }

    public function test_a_failed_call_costs_no_credit_and_may_be_repeated(): void
    {
        $this->configure();
        $site = $this->customer();
        $id = (string) Str::uuid();
        $fail = fn (mixed $answer): SeoProCall => tap(new SeoProCall, function () use ($answer, $site, $id): void {
            $this->api[self::RANK] = $answer;
            $this->assertError($this->rank($site, ['request_id' => $id]), 502, 'provider_error');
            $this->cms('GET', '/status', $site)->assertJsonPath('live_credits.used', 0);
        });

        $fail(fn () => Http::response(['error' => 'fake-dataforseo-secret'], 500));
        $this->assertSame([0, 'released'], [$this->lastCall()->cost_micros, $this->lastCall()->state]);
        $this->assertSame('http_500', SeoProProvider::named('dataforseo')->last_error);

        // DataForSEO reports errors with HTTP 200.
        $fail($this->data(cost: 0.004, code: 40103));
        $this->assertSame([4000, 'dataforseo_40103'], [$this->lastCall()->cost_micros, SeoProProvider::named('dataforseo')->last_error]);

        // Sent and never answered: it may have been charged, so the estimate stays.
        $fail(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        $this->assertSame([22000, 'timeout'], [$this->lastCall()->cost_micros, SeoProProvider::named('dataforseo')->last_error]);
        $fail(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));
        $this->assertSame([0, 'unreachable'], [$this->lastCall()->cost_micros, SeoProProvider::named('dataforseo')->last_error]);
        $fail(fn () => Http::response('<html>', 200));
        $this->assertSame(22000, $this->lastCall()->cost_micros);

        // A redirect is not followed.
        $fail(fn () => Http::response('', 302, ['Location' => 'https://evil.test/']));

        $this->api[self::RANK] = $this->data();
        $this->rank($site, ['request_id' => $id])->assertOk()->assertJsonPath('credits.used', 1);
        $this->assertNull(SeoProProvider::named('dataforseo')->last_error);
        $this->assertSame(1, SeoProCall::query()->whereNotNull('request_id')->count());
    }

    public function test_a_crashed_call_gives_its_credit_back_and_keeps_its_estimate(): void
    {
        $this->configure();
        $site = $this->customer(credits: 1);
        $ledger = app(SeoProLedger::class);
        $id = (string) Str::uuid();
        $dead = $ledger->reserve($site, $id, hash('sha256', 'x'), 'rank', 'dataforseo', 1, 1, 22000);
        $this->assertInstanceOf(SeoProCall::class, $dead);
        $this->assertSame(1, $ledger->used($site));

        $this->travel(SeoProLedger::RUN_SECONDS + 1)->seconds();
        $this->assertSame([0, 22000], [$ledger->used($site), $ledger->spentToday()]);
        $new = $ledger->reserve($site, $id, hash('sha256', 'x'), 'rank', 'dataforseo', 1, 1, 22000);
        $this->assertNotSame($dead->id, $new->id);

        // The dead process comes back late: it books nothing.
        $ledger->settle($dead, ['late' => true], 9.0);
        $this->assertSame([1, 44000], [$ledger->used($site), $ledger->spentToday()]);
    }

    public function test_the_daily_cap_stops_every_site_and_uses_the_real_cost(): void
    {
        $this->configure(0.05);
        $site = $this->customer();
        $other = $this->customer('baska', 'baska.com.tr');
        $this->api[self::RANK] = $this->data(cost: 0.02);
        $this->rank($site)->assertOk();
        // 0.020 real + 0.022 estimated fits; the estimate alone twice would not leave the third.
        $this->rank($other)->assertOk();
        $this->assertSame(40000, app(SeoProLedger::class)->spentToday());
        $this->assertError($this->rank($other), 503, 'budget_reached');
        $this->cms('GET', '/status', $other)->assertJsonPath('credits.used', 1);

        // Free measurements go on, and tomorrow everything does.
        $this->api[self::PAGESPEED] = ['lighthouseResult' => ['categories' => [], 'audits' => []]];
        $this->cms('POST', '/pagespeed', $site, ['request_id' => (string) Str::uuid(), 'url' => 'https://firma.com.tr/', 'strategy' => 'mobile'])->assertOk()->assertJsonPath('credits.used', 1);
        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->rank($other)->assertOk();
    }

    public function test_running_calls_count_against_the_cap(): void
    {
        $this->configure(0.03);
        $site = $this->customer();
        $inside = null;
        $this->api[self::RANK] = function () use ($site, &$inside) {
            $inside ??= $this->rank($site);

            return Http::response($this->data());
        };
        $this->rank($site)->assertOk();
        $this->assertError($inside, 503, 'budget_reached');
    }

    public function test_one_site_cannot_use_up_the_day_of_the_others(): void
    {
        $this->configure(5, 0.05);
        $site = $this->customer();
        $other = $this->customer('baska', 'baska.com.tr');
        $inside = null;
        $this->api[self::RANK] = fn () => Http::response($this->data(cost: 0.02));
        $this->rank($site)->assertOk();
        $this->api[self::RANK] = function () use ($site, &$inside) {
            // 0.020 spent and 0.022 booked: another one at the same time does not fit.
            $inside ??= $this->rank($site);

            return Http::response($this->data(cost: 0.02));
        };
        $this->rank($site)->assertOk();
        $this->assertError($inside, 503, 'budget_reached');
        $this->assertError($this->rank($site), 503, 'budget_reached');
        $this->cms('GET', '/status', $site)->assertJsonPath('credits.used', 2);

        $this->rank($other)->assertOk();
        $this->assertSame([40000, 60000], [app(SeoProLedger::class)->spentToday($site), app(SeoProLedger::class)->spentToday()]);
        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->rank($site)->assertOk();
    }

    public function test_the_share_of_a_site_never_passes_the_platform_cap_and_zero_closes_it(): void
    {
        $this->configure(0.03, 9);
        $this->assertSame(30_000, SeoProSetting::current()->siteCapMicros());
        $site = $this->customer();
        SeoProSetting::query()->whereKey(1)->update(['daily_cap_usd' => 5, 'site_daily_cap_usd' => 0]);
        $this->cms('GET', '/status', $site)->assertJsonPath('providers.keywords', false)->assertJsonPath('providers.pagespeed', true);
        $this->assertError($this->rank($site), 409, 'not_configured');
    }

    public function test_a_measurement_is_about_the_sites_own_proven_host(): void
    {
        $this->configure();
        $this->api[self::RANK] = $this->data();

        $unproven = $this->customer('sahte', 'sahte.com.tr', proven: false);
        $this->assertError($this->rank($unproven), 422, 'validation_failed');
        $this->assertError($this->cms('POST', '/backlinks', $unproven, ['request_id' => (string) Str::uuid(), 'limit' => 5]), 422, 'validation_failed');

        // A domain another site holds as well belongs to nobody here.
        $site = $this->customer();
        $site->domains()->delete();
        $twin = $this->customer('ikiz', 'ikiz.com.tr');
        $twin->domains()->create(['domain' => 'firma.com.tr']);
        $this->assertError($this->rank($site), 422, 'validation_failed');

        // Host down: temporary, not a "no".
        $this->api['https://ikiz.com.tr/.well-known/deamon-host-proof'] = fn () => Http::response('', 503);
        $this->assertError($this->rank($twin), 502, 'provider_error');
        $this->assertSame(0, SeoProCall::query()->count());
        $this->assertSame([], $this->sent(self::RANK));
    }

    public function test_page_speed_only_opens_the_sites_own_pages(): void
    {
        $this->configure();
        $this->api[self::PAGESPEED] = ['lighthouseResult' => ['categories' => [], 'audits' => []]];
        $site = $this->customer();
        $test = fn ($site, string $url) => $this->cms('POST', '/pagespeed', $site, ['request_id' => (string) Str::uuid(), 'url' => $url, 'strategy' => 'mobile']);
        foreach (['https://firma.com.tr/', 'https://www.firma.com.tr/iletisim?x=1'] as $url) {
            $test($site, $url)->assertOk();
        }
        foreach (['https://rakip.com/', 'https://firma.com.tr.evil.com/', 'https://a.firma.com.tr/', 'https://firma.com.tr@evil.com/', 'https://firma.com.tr:8443/', 'https://firma.com.tr\\@evil.com/', 'https://firma.testdomain.tr/'] as $url) {
            $this->assertError($test($site, $url), 422, 'validation_failed');
        }

        // The platform host counts only while it is the primary domain, and only for page speed.
        $draft = $this->customer('taslak', 'taslak.testdomain.tr', proven: false);
        $test($draft, 'https://taslak.testdomain.tr/')->assertOk();
        $this->assertError($test($draft, 'https://firma.testdomain.tr/'), 422, 'validation_failed');
        $this->assertError($this->rank($draft), 422, 'validation_failed');
    }

    public function test_each_verified_site_has_its_own_request_limit(): void
    {
        config(['seo_pro.site_per_minute' => 2]);
        $site = $this->customer();
        $this->cms('GET', '/status', $site)->assertOk();
        $this->cms('GET', '/status', $site)->assertOk();
        $this->assertError($this->cms('GET', '/status', $site), 429, 'rate_limited');
        $this->cms('GET', '/status', $this->customer('baska', 'baska.com.tr'))->assertOk();
    }

    public function test_an_answer_that_quotes_the_key_goes_nowhere(): void
    {
        Log::spy();
        $this->configure();
        $site = $this->customer();
        $this->api[self::RANK] = $this->data([$this->organic(1, 'https://x.com/', 'key fake-dataforseo-secret')]);
        $this->assertError($this->rank($site), 502, 'provider_error');
        $this->assertNoSecret((string) json_encode(SeoProCall::query()->toBase()->get()));
        $this->assertNoSecret((string) json_encode(SeoProProvider::query()->toBase()->get()));
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_answers_go_after_a_day_and_rows_after_thirteen_months(): void
    {
        $this->configure();
        $site = $this->customer();
        $this->api[self::RANK] = $this->data();
        $this->rank($site)->assertOk();
        $this->travel(23)->hours();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertNotNull($this->lastCall()->answer);
        $this->travel(2)->hours();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame([null, null, 1], [$this->lastCall()->answer, $this->lastCall()->request_id, $this->lastCall()->credits]);
        $this->travel(12)->months();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame(1, SeoProCall::query()->count());
        $this->travel(2)->months();
        $this->artisan('seo-pro:prune')->assertSuccessful();
        $this->assertSame(0, SeoProCall::query()->count());
    }
}
