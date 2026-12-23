<?php

namespace Tests\Feature\SearchConsole;

use App\Jobs\CheckSiteSearchHostJob;
use App\Jobs\RefreshSearchHostProofsJob;
use App\Models\SearchConsoleSetting;
use App\Models\Site;
use App\Services\SearchConsole\HostProofProbe;
use App\Services\SearchConsole\SiteSearchHosts;
use App\Services\SitePackages\SiteAgreementManager;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/** Does the domain really serve the site? See "Which data belongs to a site" in docs/modules/search-console.md. */
class HostProofTest extends SearchConsoleTestCase
{
    private const HOST = 'firma.com.tr';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo('2026-12-23 12:00:00');
        $this->connectGoogle(['access_token_expires_at' => now()->addDays(30)]);
        $this->properties = ['sc-domain:'.self::HOST];
        $this->site = $this->customer('firma', self::HOST);
    }

    public function test_the_host_gets_a_challenge_and_nothing_else(): void
    {
        $this->assertProven();

        $this->assertCount(1, $this->probes);
        $request = $this->probes[0];
        $this->assertSame('GET', $request->method());
        $this->assertMatchesRegularExpression('~\Ahttps://firma\.com\.tr/\.well-known/deamon-host-proof\?challenge=[0-9a-f]{64}\z~', $request->url());
        $this->assertSame('', $request->body());
        foreach (array_keys($request->headers()) as $header) {
            $this->assertStringStartsNotWith('x-deamon', strtolower((string) $header));
            $this->assertNotContains(strtolower((string) $header), ['authorization', 'cookie']);
        }
        $this->assertStringNotContainsString($this->site->id, $request->url().json_encode($request->headers()));

        // Every question is a new one, so an old proof is worth nothing.
        app(SiteSearchHosts::class)->refresh($this->site);
        $this->assertNotSame($request->url(), $this->probes[1]->url());
    }

    public function test_the_proof_is_the_agreed_one(): void
    {
        $this->assertSame(
            hash_hmac('sha256', 'deamon-host-proof|firma.com.tr|'.str_repeat('a', 64), 'secret'),
            HostProofProbe::proof('secret', 'Firma.com.tr', str_repeat('a', 64)),
        );
    }

    #[DataProvider('refusals')]
    public function test_an_answer_without_a_valid_proof_refuses(Closure $answer): void
    {
        $this->hostAnswers[self::HOST] = $answer;
        $this->assertRefused();
        // Kept for five minutes.
        unset($this->hostAnswers[self::HOST]);
        $this->assertRefused();
        $this->travel(6)->minutes();
        $this->assertProven();

        // It also takes an earlier proof away at once.
        $this->hostAnswers[self::HOST] = $answer;
        app(SiteSearchHosts::class)->refresh($this->site);
        $this->assertRefused();
        $this->hostAnswers[self::HOST] = self::unavailable();
        $this->travel(6)->minutes();
        $this->assertUnreachable();
    }

    public static function refusals(): array
    {
        $proof = static fn (Request $request, string $host): string => hash_hmac('sha256', 'deamon-host-proof|'.$host.'|'.$request->data()['challenge'], 'agent-secret-of-firma');

        return [
            'a page' => [static fn () => Http::response('<html></html>')],
            'no such page' => [static fn () => Http::response('', 404)],
            'forbidden' => [static fn () => Http::response('', 403)],
            'a redirect, whatever it carries' => [static fn (Request $request) => Http::response(['proof' => $proof($request, 'firma.com.tr')], 301, ['Location' => 'https://firma.com.tr/'])],
            'proof of another host' => [static fn (Request $request) => Http::response(['proof' => $proof($request, 'diger.com.tr')])],
            'secret of another site' => [static fn (Request $request) => Http::response(['proof' => hash_hmac('sha256', 'deamon-host-proof|firma.com.tr|'.$request->data()['challenge'], 'agent-secret-of-diger')])],
            'proof of another challenge' => [static fn () => Http::response(['proof' => hash_hmac('sha256', 'deamon-host-proof|firma.com.tr|'.str_repeat('0', 64), 'agent-secret-of-firma')])],
            'proof in a list' => [static fn (Request $request) => Http::response(['proof' => [$proof($request, 'firma.com.tr')]])],
            'an answer too long' => [static fn (Request $request) => Http::response(['proof' => $proof($request, 'firma.com.tr'), 'x' => str_repeat('x', 5000)])],
            'a name that does not exist' => [static fn () => throw new ConnectionException('cURL error 6: Could not resolve host: firma.com.tr')],
        ];
    }

    #[DataProvider('faults')]
    public function test_a_passing_fault_is_never_a_missing_property(Closure $answer): void
    {
        $this->hostAnswers[self::HOST] = $answer;
        $this->assertUnreachable();
        $this->cms('GET', '/status', $this->site)->assertOk()->assertExactJson([
            'ok' => true, 'connected' => true, 'property' => null, 'host' => self::HOST, 'reason' => null,
        ]);
        $this->assertCount(1, $this->probes);

        // Asked again after at most 30 seconds.
        unset($this->hostAnswers[self::HOST]);
        $this->travel(30)->seconds();
        $this->assertProven();
    }

    public static function faults(): array
    {
        return [
            'timeout' => [static fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
            'connection refused' => [static fn () => throw new ConnectionException('cURL error 7: Failed to connect')],
            'too many requests' => [static fn () => Http::response('', 429)],
            'server fault' => [static fn () => Http::response('', 500)],
            'maintenance' => [static fn () => Http::response('<html></html>', 503)],
        ];
    }

    public function test_a_dead_resolver_is_not_a_missing_name(): void
    {
        $this->resolverWorks = false;
        $this->hostAnswers[self::HOST] = static fn () => throw new ConnectionException('cURL error 6: Could not resolve host: firma.com.tr');

        $this->assertUnreachable();
    }

    public function test_the_www_twin_counts_and_a_fault_of_one_is_not_a_no_of_both(): void
    {
        $this->hostAnswers[self::HOST] = static fn () => Http::response('', 301, ['Location' => 'https://www.firma.com.tr/']);
        $this->served['www.'.self::HOST] = 'agent-secret-of-firma';
        $this->hostAnswers['www.'.self::HOST] = self::unavailable();
        $this->assertUnreachable();

        unset($this->hostAnswers['www.'.self::HOST]);
        $this->travel(1)->minutes();
        $this->assertProven();
    }

    public function test_the_last_proof_stands_in_for_seven_days(): void
    {
        $this->assertProven();
        $this->hostAnswers[self::HOST] = self::unavailable();

        // Not asked at all within a day.
        $this->travel(23)->hours();
        $this->assertProven();
        $this->assertCount(1, $this->probes);

        $this->travelTo('2026-12-30 11:59:00');
        $this->assertProven();
        $this->assertCount(2, $this->probes);
        $this->assertProven();
        $this->assertCount(2, $this->probes);

        $this->travelTo('2026-12-30 12:00:30');
        $this->assertUnreachable();
    }

    public function test_a_day_old_proof_is_renewed_or_lost(): void
    {
        $this->assertProven();
        $this->travel(25)->hours();
        $this->assertProven();
        $this->assertCount(2, $this->probes);

        $this->served[self::HOST] = 'agent-secret-of-another-site';
        $this->travel(25)->hours();
        $this->assertRefused();
    }

    public function test_due_proofs_are_renewed_outside_requests(): void
    {
        $second = $this->customer('ikinci', 'ikinci.com.tr');
        $without = $this->customer('paketsiz', 'paketsiz.com.tr');
        $this->customer('sozlesmesiz', 'sozlesmesiz.com.tr');
        foreach ([$this->site, $second, $without] as $site) {
            $this->agree($site, 'kurumsal');
        }
        foreach ([$this->site, $second] as $site) {
            app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-plus'), [], null, null);
        }

        $run = function (): array {
            Queue::fake();
            app()->call([new RefreshSearchHostProofsJob, 'handle']);

            return Queue::pushed(CheckSiteSearchHostJob::class)->map(fn (CheckSiteSearchHostJob $job): array => [
                $job->siteId, (int) now()->diffInSeconds($job->delay),
            ])->all();
        };

        $due = $run();
        $this->assertEqualsCanonicalizing([$this->site->id, $second->id], array_column($due, 0));
        $this->assertSame([0, RefreshSearchHostProofsJob::SPACING_SECONDS], array_column($due, 1));

        foreach ($due as [$id]) {
            app()->call([new CheckSiteSearchHostJob($id), 'handle']);
        }
        $this->assertCount(2, $this->probes);
        $this->assertSame([], $run());
        // Queued twice: the second one has nothing to do.
        app()->call([new CheckSiteSearchHostJob($this->site->id), 'handle']);
        $this->assertCount(2, $this->probes);

        // Before the day is over, so no request ever waits.
        $this->travel(21)->hours();
        $this->assertCount(2, $run());

        $this->connectGoogle();
        SearchConsoleSetting::query()->update(['broken_at' => now()]);
        $this->assertSame([], $run());
    }

    private static function unavailable(): Closure
    {
        return static fn () => Http::response('', 503);
    }

    private function assertProven(): void
    {
        $this->cms('GET', '/status', $this->site)->assertOk()->assertJsonPath('property', 'sc-domain:'.self::HOST);
    }

    private function assertRefused(): void
    {
        $this->cms('GET', '/status', $this->site)->assertOk()->assertJsonPath('property', null)->assertJsonPath('reason', 'property_missing');
        $this->assertError($this->cms('POST', '/query', $this->site, $this->ask()), 404, 'property_missing');
    }

    private function assertUnreachable(): void
    {
        $answer = $this->cms('POST', '/query', $this->site, $this->ask());
        $this->assertError($answer, 502, 'google_error');
        $this->assertStringContainsString('ulaşılamadığı', $answer->json('message'));
    }
}
