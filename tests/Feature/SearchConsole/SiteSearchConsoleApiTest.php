<?php

namespace Tests\Feature\SearchConsole;

use App\Models\AuditLog;
use App\Models\SearchConsoleSetting;
use App\Models\SiteDomain;
use App\Services\SitePackages\SiteAgreementManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class SiteSearchConsoleApiTest extends SearchConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_every_call_needs_the_signature_of_the_site(): void
    {
        $this->connectGoogle();
        $site = $this->customer('firma', 'firma.com.tr');

        foreach ([['GET', '/status', null], ['POST', '/query', $this->ask()], ['POST', '/inspect', ['url' => 'https://firma.com.tr/']], ['GET', '/sitemaps', null]] as [$method, $uri, $body]) {
            $this->cms($method, $uri, $site, $body, 'another-secret')->assertStatus(401)->assertJsonPath('error', 'unauthorized');
        }
        $this->getJson('/internal/site/v1/search-console/status')->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_status_answers_with_the_property_of_the_site(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];

        $this->cms('GET', '/status', $this->customer('firma', 'firma.com.tr'))->assertOk()->assertExactJson([
            'ok' => true, 'connected' => true, 'property' => 'sc-domain:firma.com.tr', 'host' => 'firma.com.tr', 'reason' => null,
        ]);
    }

    public function test_status_says_why_there_is_no_data(): void
    {
        $site = $this->customer('firma', 'firma.com.tr');
        $this->cms('GET', '/status', $site)->assertOk()->assertExactJson([
            'ok' => true, 'connected' => false, 'property' => null, 'host' => 'firma.com.tr', 'reason' => 'not_connected',
        ]);

        $this->connectGoogle();
        $this->cms('GET', '/status', $site)->assertOk()->assertExactJson([
            'ok' => true, 'connected' => true, 'property' => null, 'host' => 'firma.com.tr', 'reason' => 'property_missing',
        ]);
    }

    public function test_status_stays_200_when_google_does_not_answer(): void
    {
        $this->connectGoogle();
        $this->google[self::SITES] = fn () => Http::response([], 503);

        $this->cms('GET', '/status', $this->customer('firma', 'firma.com.tr'))->assertOk()
            ->assertJsonPath('connected', true)->assertJsonPath('property', null)->assertJsonPath('reason', null);
    }

    public function test_query_sends_the_host_filter_and_returns_clean_rows(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $url = $this->queryUrl('sc-domain:firma.com.tr');
        $this->google[$url] = ['rows' => [
            ['keys' => ['https://firma.com.tr/a', 'tel örgü'], 'clicks' => 3.0, 'impressions' => 40.0, 'ctr' => 0.075, 'position' => 4.5, 'extra' => 'x'],
            ['keys' => ['https://www.firma.com.tr/', 'çit'], 'clicks' => 0, 'impressions' => 2, 'ctr' => 0, 'position' => 9],
        ]];

        $answer = $this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask(['dimensions' => ['page', 'query'], 'start_row' => 100]))->assertOk();

        $this->assertSame(['ok' => true, 'rows' => [
            ['keys' => ['https://firma.com.tr/a', 'tel örgü'], 'clicks' => 3, 'impressions' => 40, 'ctr' => 0.075, 'position' => 4.5],
            ['keys' => ['https://www.firma.com.tr/', 'çit'], 'clicks' => 0, 'impressions' => 2, 'ctr' => 0.0, 'position' => 9.0],
        ]], $answer->json());

        $sent = $this->sent($url)[0];
        $this->assertSame(['page', 'query'], $sent['dimensions']);
        $this->assertSame([100, 100], [$sent['rowLimit'], $sent['startRow']]);
        $this->assertSame([['groupType' => 'and', 'filters' => [[
            'dimension' => 'page',
            'operator' => 'includingRegex',
            'expression' => '^https?://(firma\.com\.tr|www\.firma\.com\.tr)(:[0-9]+)?/',
        ]]]], $sent['dimensionFilterGroups']);
        Http::assertSent(fn (Request $request): bool => $request->url() === $url && $request->hasHeader('Authorization', 'Bearer fake-access-token'));
    }

    public function test_totals_carry_the_host_filter_too(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $url = $this->queryUrl('sc-domain:firma.com.tr');
        $this->google[$url] = ['rows' => [['clicks' => 5, 'impressions' => 50, 'ctr' => 0.1, 'position' => 2]]];

        $this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask(['dimensions' => []]))->assertOk()
            ->assertJsonPath('rows.0.keys', [])->assertJsonPath('rows.0.clicks', 5);

        $this->assertCount(1, $this->sent($url)[0]['dimensionFilterGroups']);
    }

    /**
     * @param  list<string>  $properties
     */
    #[DataProvider('propertyOrder')]
    public function test_the_property_is_chosen_in_order(array $properties, ?string $expected, ?string $canonical = null): void
    {
        $this->connectGoogle();
        $this->properties = $properties;

        $this->cms('GET', '/status', $this->customer('sube', 'sube.firma.com.tr', ['cms_canonical_host' => $canonical]))
            ->assertOk()->assertJsonPath('property', $expected);
    }

    public static function propertyOrder(): array
    {
        return [
            'own domain property first' => [['sc-domain:firma.com.tr', 'https://sube.firma.com.tr/', 'sc-domain:sube.firma.com.tr'], 'sc-domain:sube.firma.com.tr'],
            'then the https prefix' => [['sc-domain:firma.com.tr', 'https://www.sube.firma.com.tr/', 'https://sube.firma.com.tr/'], 'https://sube.firma.com.tr/'],
            'the prefix visitors end up on' => [['https://www.sube.firma.com.tr/', 'https://sube.firma.com.tr/'], 'https://www.sube.firma.com.tr/', 'www.sube.firma.com.tr'],
            'then a parent domain property' => [['sc-domain:firma.com.tr', 'sc-domain:com.tr'], 'sc-domain:firma.com.tr'],
            'never a public suffix' => [['sc-domain:com.tr', 'sc-domain:tr'], null],
            'never a sibling or look-alike' => [['sc-domain:diger.firma.com.tr', 'https://firma.com.tr/', 'http://sube.firma.com.tr/', 'sc-domain:xsube.firma.com.tr'], null],
        ];
    }

    public function test_an_unverified_property_is_not_used(): void
    {
        $this->connectGoogle();
        $this->google[self::SITES] = ['siteEntry' => [['siteUrl' => 'sc-domain:firma.com.tr', 'permissionLevel' => 'siteUnverifiedUser']]];

        $this->assertError($this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask()), 404, 'property_missing');
    }

    public function test_two_sites_under_one_property_stay_apart(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:holding.com.tr'];
        $a = $this->customer('a', 'a.holding.com.tr');
        $b = $this->customer('b', 'b.holding.com.tr');
        $url = $this->queryUrl('sc-domain:holding.com.tr');
        // Google ignoring the filter must not leak either.
        $rows = array_map(static fn (string $page): array => ['keys' => [$page], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1], [
            'https://a.holding.com.tr/x', 'https://b.holding.com.tr/y', 'https://holding.com.tr/', 'https://a.holding.com.tr.evil.com/',
            'https://xa.holding.com.tr/', 'https://evil.com/https://a.holding.com.tr/', 'https://a.holding.com.tr@b.holding.com.tr/',
        ]);
        $this->google[$url] = ['rows' => $rows];
        $this->google[self::SITES.'/'.rawurlencode('sc-domain:holding.com.tr').'/sitemaps'] = ['sitemap' => [
            ['path' => 'https://a.holding.com.tr/sitemap.xml', 'lastSubmitted' => '2026-12-01T00:00:00Z', 'isPending' => false, 'errors' => '2', 'warnings' => '1'],
            ['path' => 'https://b.holding.com.tr/sitemap.xml', 'errors' => '0', 'warnings' => '0'],
        ]];

        $this->assertSame(['https://a.holding.com.tr/x'], $this->cms('POST', '/query', $a, $this->ask())->assertOk()->json('rows.*.keys.0'));
        $this->assertSame(['https://b.holding.com.tr/y'], $this->cms('POST', '/query', $b, $this->ask())->assertOk()->json('rows.*.keys.0'));

        $patterns = array_map(static fn (array $body): string => $body['dimensionFilterGroups'][0]['filters'][0]['expression'], $this->sent($url));
        $this->assertCount(2, $patterns);
        foreach ([[$patterns[0], 0], [$patterns[1], 1]] as [$pattern, $own]) {
            $matches = array_keys(array_filter($rows, static fn (array $row): bool => preg_match('~'.$pattern.'~', $row['keys'][0]) === 1));
            $this->assertSame([$own], $matches);
        }

        $this->assertSame([[
            'path' => 'https://a.holding.com.tr/sitemap.xml', 'last_submitted' => '2026-12-01T00:00:00Z', 'last_downloaded' => null,
            'is_pending' => false, 'errors' => 2, 'warnings' => 1,
        ]], $this->cms('GET', '/sitemaps', $a)->assertOk()->json('sitemaps'));
        $this->assertSame(['https://b.holding.com.tr/sitemap.xml'], $this->cms('GET', '/sitemaps', $b)->assertOk()->json('sitemaps.*.path'));
    }

    public function test_a_site_cannot_inspect_another_host(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:holding.com.tr'];
        $site = $this->customer('a', 'a.holding.com.tr');
        $this->customer('b', 'b.holding.com.tr');

        foreach ([
            'https://b.holding.com.tr/', 'https://holding.com.tr/', 'https://a.holding.com.tr@b.holding.com.tr/', 'https://b.holding.com.tr\\@a.holding.com.tr/',
            'https://a.holding.com.tr.b.holding.com.tr/', 'http://a.holding.com.tr/', 'https://a.holding.com.tr:8443/', "https://a.holding.com.tr/\n", 'sc-domain:holding.com.tr', '',
        ] as $url) {
            $this->assertError($this->cms('POST', '/inspect', $site, ['url' => $url]), 422, 'validation_failed');
        }
        $this->assertSame([], $this->sent(self::INSPECT));
    }

    public function test_a_domain_typed_in_plane_opens_nothing_until_it_serves_the_site(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:baskasi.com.tr'];
        $site = $this->customer('firma', 'baskasi.com.tr');
        SiteDomain::query()->update(['verified_at' => now()]);

        // Nobody answers there, another Deamon site does, and a page that says yes to everything.
        unset($this->served['baskasi.com.tr']);
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 404, 'property_missing');

        $this->travel(10)->minutes();
        $this->served['baskasi.com.tr'] = 'agent-secret-of-another-site';
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 404, 'property_missing');

        $this->travel(10)->minutes();
        $this->google['https://baskasi.com.tr/internal/control/v1/health'] = fn () => Http::response('<html></html>');
        $this->assertError($this->cms('POST', '/inspect', $site, ['url' => 'https://baskasi.com.tr/']), 404, 'property_missing');

        // A redirect to the site is not the site.
        $this->travel(10)->minutes();
        $this->google['https://baskasi.com.tr/internal/control/v1/health'] = fn () => Http::response(['deamon_version' => '2.0.4'], 301, ['Location' => 'https://firma.com.tr/']);
        $this->assertError($this->cms('GET', '/sitemaps', $site), 404, 'property_missing');

        $this->assertSame([], $this->sent($this->queryUrl('sc-domain:baskasi.com.tr')));
    }

    public function test_a_domain_of_another_site_is_never_shared(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $owner = $this->customer('sahip', 'firma.com.tr');
        SiteDomain::query()->where('site_id', $owner->id)->where('domain', 'www.firma.com.tr')->delete();
        $url = $this->queryUrl('sc-domain:firma.com.tr');
        $this->google[$url] = ['rows' => []];

        // The www twin as another site's own row: the owner keeps the bare host, the other gets nothing.
        $other = $this->site(['slug' => 'diger', 'primary_domain' => 'www.firma.com.tr', 'agent_secret_encrypted' => 'agent-secret-of-diger']);
        $other->domains()->create(['domain' => 'www.firma.com.tr', 'is_primary' => true]);
        $this->served['www.firma.com.tr'] = 'agent-secret-of-diger';

        $this->cms('POST', '/query', $owner, $this->ask())->assertOk();
        $this->assertStringContainsString('(firma\.com\.tr)', $this->sent($url)[0]['dimensionFilterGroups'][0]['filters'][0]['expression']);
        $this->assertError($this->cms('POST', '/query', $other, $this->ask()), 404, 'property_missing');

        // An archived site still holds its domain.
        $owner->delete();
        $this->assertError($this->cms('POST', '/query', $other, $this->ask()), 404, 'property_missing');
    }

    public function test_platform_hosts_have_no_search_data(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:testdomain.tr', 'sc-domain:sitedemo.tr', 'sc-domain:firma.com.tr'];
        $site = $this->customer('deneme', 'deneme.testdomain.tr');
        $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('host', null)->assertJsonPath('reason', 'property_missing');

        // With a customer domain next to it, that one counts.
        $site->domains()->create(['domain' => 'firma.com.tr']);
        $this->served['firma.com.tr'] = 'agent-secret-of-deneme';
        $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('host', 'firma.com.tr')->assertJsonPath('property', 'sc-domain:firma.com.tr');
    }

    public function test_unknown_fields_are_refused(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr', 'sc-domain:diger.com.tr'];
        $site = $this->customer('firma', 'firma.com.tr');

        foreach (['property' => 'sc-domain:diger.com.tr', 'siteUrl' => 'sc-domain:diger.com.tr', 'site' => 'x', 'host' => 'diger.com.tr', 'dimensionFilterGroups' => []] as $field => $value) {
            $this->assertError($this->cms('POST', '/query', $site, $this->ask([$field => $value])), 422, 'validation_failed');
            $this->assertError($this->cms('POST', '/inspect', $site, ['url' => 'https://firma.com.tr/', $field => $value]), 422, 'validation_failed');
        }
        $this->assertError($this->cms('GET', '/sitemaps?property=sc-domain:diger.com.tr', $site), 422, 'validation_failed');
        $this->assertError($this->cms('GET', '/status', $site, ['host' => 'diger.com.tr']), 422, 'validation_failed');
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>|string  $change
     */
    #[DataProvider('badQueries')]
    public function test_a_bad_query_is_refused(array|string $change): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->connectGoogle();

        $this->assertError($this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), is_string($change) ? $change : $this->ask($change)), 422, 'validation_failed');
        Http::assertNothingSent();
    }

    public static function badQueries(): array
    {
        return [
            'no JSON' => ['x'],
            'a list' => ['["start_date"]'],
            'date form' => [['start_date' => '1.12.2026']],
            'no such day' => [['start_date' => '2026-02-30']],
            'end before start' => [['start_date' => '2026-12-02', 'end_date' => '2026-12-01']],
            'end in the future' => [['end_date' => '2026-12-24']],
            'too long' => [['start_date' => '2025-08-19', 'end_date' => '2026-12-23']],
            'unknown dimension' => [['dimensions' => ['searchAppearance']]],
            'double dimension' => [['dimensions' => ['page', 'page']]],
            'four dimensions' => [['dimensions' => ['page', 'date', 'query', 'device']]],
            'dimension map' => [['dimensions' => ['a' => 'page']]],
            'no rows' => [['row_limit' => 0]],
            'too many rows' => [['row_limit' => 5001]],
            'text number' => [['row_limit' => '10']],
            'negative start' => [['start_row' => -1]],
        ];
    }

    public function test_the_longest_range_is_allowed(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[$this->queryUrl('sc-domain:firma.com.tr')] = [];

        $this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask(['start_date' => '2025-08-20', 'end_date' => '2026-12-23']))
            ->assertOk()->assertJsonPath('rows', []);
    }

    public function test_the_add_on_is_required_once_a_site_has_a_package(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[$this->queryUrl('sc-domain:firma.com.tr')] = ['rows' => []];
        $site = $this->customer('firma', 'firma.com.tr');
        $this->cms('POST', '/query', $site, $this->ask())->assertOk();

        $agreement = $this->agree($site, 'kurumsal');
        foreach ([['GET', '/status', null], ['POST', '/query', $this->ask()], ['POST', '/inspect', ['url' => 'https://firma.com.tr/']], ['GET', '/sitemaps', null]] as [$method, $uri, $body]) {
            $this->assertError($this->cms($method, $uri, $site, $body), 403, 'addon_required');
        }

        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-plus'), [], null, null);
        $this->cms('POST', '/query', $site, $this->ask())->assertOk();
        $this->assertSame(1, $agreement->addons()->count());
    }

    public function test_a_package_with_every_module_has_it(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $site = $this->customer('firma', 'firma.com.tr');
        $this->agree($site, 'gelistirici');

        $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('reason', null);
    }

    public function test_inspect_returns_the_index_state(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[self::INSPECT] = ['inspectionResult' => ['inspectionResultLink' => 'https://search.google.com/x', 'indexStatusResult' => [
            'verdict' => 'PASS', 'coverageState' => 'Submitted and indexed', 'robotsTxtState' => 'ALLOWED', 'indexingState' => 'INDEXING_ALLOWED',
            'pageFetchState' => 'SUCCESSFUL', 'googleCanonical' => 'https://firma.com.tr/a', 'lastCrawlTime' => '2026-12-20T08:00:00Z',
        ]]];

        $this->cms('POST', '/inspect', $this->customer('firma', 'firma.com.tr'), ['url' => 'https://firma.com.tr/a'])->assertOk()->assertExactJson(['ok' => true, 'result' => [
            'verdict' => 'PASS', 'coverage_state' => 'Submitted and indexed', 'robots_txt_state' => 'ALLOWED', 'indexing_state' => 'INDEXING_ALLOWED',
            'page_fetch_state' => 'SUCCESSFUL', 'google_canonical' => 'https://firma.com.tr/a', 'user_canonical' => null, 'last_crawl_time' => '2026-12-20T08:00:00Z',
        ]]);
        $this->assertSame([['inspectionUrl' => 'https://firma.com.tr/a', 'siteUrl' => 'sc-domain:firma.com.tr']], $this->sent(self::INSPECT));
    }

    public function test_inspect_stays_inside_a_prefix_property(): void
    {
        $this->connectGoogle();
        $this->properties = ['https://firma.com.tr/'];
        $this->google[self::INSPECT] = ['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]];
        $site = $this->customer('firma', 'firma.com.tr');

        $this->assertError($this->cms('POST', '/inspect', $site, ['url' => 'https://www.firma.com.tr/']), 422, 'validation_failed');
        $this->cms('POST', '/inspect', $site, ['url' => 'https://firma.com.tr'])->assertOk();
        $this->assertSame('https://firma.com.tr/', $this->sent(self::INSPECT)[0]['inspectionUrl']);
    }

    public function test_inspections_have_a_daily_limit_per_site(): void
    {
        $this->travelTo('2026-12-23 12:00:00');
        $this->connectGoogle(['access_token_expires_at' => now()->addDays(3)]);
        $this->properties = ['sc-domain:firma.com.tr', 'sc-domain:diger.com.tr'];
        $this->google[self::INSPECT] = fn () => Http::response([], 500);
        $site = $this->customer('firma', 'firma.com.tr');
        $other = $this->customer('diger', 'diger.com.tr');
        $inspect = fn ($site, string $path) => $this->cms('POST', '/inspect', $site, ['url' => 'https://'.$site->primary_domain.$path]);

        // What Google did not do is not counted.
        $this->assertError($inspect($site, '/0'), 502, 'google_error');
        $this->google[self::INSPECT] = ['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]];

        foreach (range(1, 10) as $page) {
            $inspect($site, '/'.$page)->assertOk();
        }
        $this->assertError($inspect($site, '/11'), 429, 'rate_limited');
        // An answer that is still kept costs nothing; another site has its own count.
        $inspect($site, '/10')->assertOk();
        $inspect($other, '/1')->assertOk();

        // The add-on raises it.
        $this->agree($site, 'kurumsal');
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-plus'), [], null, null);
        $inspect($site->fresh(), '/11')->assertOk();

        $this->addon('seo-plus')->update(['module_limits' => ['seo-plus' => ['inspections_daily' => 2]]]);
        $this->assertError($inspect($site->fresh(), '/12'), 429, 'rate_limited');
        $this->travelTo('2026-12-24 00:05:00');
        $inspect($site->fresh(), '/12')->assertOk();
    }

    public function test_the_same_question_is_answered_from_the_cache_for_an_hour(): void
    {
        $this->connectGoogle(['access_token_expires_at' => now()->addHours(5)]);
        $this->properties = ['sc-domain:firma.com.tr'];
        $url = $this->queryUrl('sc-domain:firma.com.tr');
        $this->google[$url] = ['rows' => []];
        $site = $this->customer('firma', 'firma.com.tr');

        $body = $this->ask();
        $this->cms('POST', '/query', $site, $body)->assertOk();
        $this->cms('POST', '/query', $site, $body)->assertOk();
        $this->assertCount(1, $this->sent($url));
        $this->cms('POST', '/query', $site, ['row_limit' => 7] + $body)->assertOk();
        $this->assertCount(2, $this->sent($url));

        $this->travel(61)->minutes();
        $this->cms('POST', '/query', $site, $body)->assertOk();
        $this->assertCount(3, $this->sent($url));
    }

    public function test_without_a_connection_there_is_no_data(): void
    {
        $site = $this->customer('firma', 'firma.com.tr');
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 409, 'not_connected');

        $this->connectGoogle(['broken_at' => now()]);
        $this->assertError($this->cms('GET', '/sitemaps', $site), 409, 'not_connected');
        Http::assertNothingSent();
    }

    public function test_an_ended_token_is_renewed_and_kept_encrypted(): void
    {
        $this->connectGoogle(['access_token_expires_at' => now()->addSeconds(30)]);
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[self::TOKEN] = ['access_token' => 'fake-new-access-token', 'expires_in' => 3599];
        $site = $this->customer('firma', 'firma.com.tr');

        $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('reason', null);

        $this->assertSame('refresh_token', $this->sent(self::TOKEN)[0]['grant_type']);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SITES && $request->hasHeader('Authorization', 'Bearer fake-new-access-token'));
        $settings = SearchConsoleSetting::current();
        $this->assertSame('fake-new-access-token', $settings->access_token);
        $this->assertNoSecret((string) json_encode($settings->getAttributes()));
        $this->assertNoSecret((string) $settings->toJson());

        $this->google[$this->queryUrl('sc-domain:firma.com.tr')] = ['rows' => []];
        $this->cms('POST', '/query', $site, $this->ask())->assertOk();
        $this->assertCount(1, $this->sent(self::TOKEN));
    }

    public function test_a_withdrawn_access_token_is_replaced_once(): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[self::TOKEN] = ['access_token' => 'fake-new-access-token', 'expires_in' => 3599];
        $this->google[$this->queryUrl('sc-domain:firma.com.tr')] = fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fake-new-access-token')
            ? Http::response(['rows' => []])
            : Http::response(['error' => ['code' => 401]], 401);

        $this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask())->assertOk();
        $this->assertCount(1, $this->sent(self::TOKEN));
    }

    public function test_invalid_grant_marks_the_connection_as_broken(): void
    {
        $this->connectGoogle(['access_token' => null]);
        $this->google[self::TOKEN] = fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400);
        $site = $this->customer('firma', 'firma.com.tr');

        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 409, 'not_connected');
        $settings = SearchConsoleSetting::current();
        $this->assertSame(['broken', 'invalid_grant'], [$settings->state(), $settings->last_error]);

        // Google is not asked again until somebody connects.
        $this->cms('GET', '/status', $site)->assertOk()->assertJsonPath('connected', false)->assertJsonPath('reason', 'not_connected');
        $this->assertCount(1, $this->sent(self::TOKEN));
        $this->assertSame(1, AuditLog::query()->where('action', 'search_console.connection_failed')->count());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('googleFaults')]
    public function test_google_faults_have_their_own_codes(int $status, array $body, int $expected, string $error, ?string $recorded): void
    {
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com.tr'];
        $this->google[$this->queryUrl('sc-domain:firma.com.tr')] = fn () => Http::response($body, $status);

        $this->assertError($this->cms('POST', '/query', $this->customer('firma', 'firma.com.tr'), $this->ask()), $expected, $error);
        $settings = SearchConsoleSetting::current();
        $this->assertSame($recorded, $settings->last_error);
        $this->assertTrue($settings->isConnected());
    }

    public static function googleFaults(): array
    {
        return [
            'too many calls' => [429, [], 429, 'rate_limited', 'google_quota'],
            'quota' => [403, ['error' => ['errors' => [['reason' => 'quotaExceeded']]]], 429, 'rate_limited', 'google_quota'],
            'API off' => [403, ['error' => ['errors' => [['reason' => 'accessNotConfigured']]]], 502, 'google_error', 'api_disabled'],
            'property lost' => [403, ['error' => ['errors' => [['reason' => 'forbidden']]]], 404, 'property_missing', null],
            'server fault' => [500, [], 502, 'google_error', 'http_500'],
            'bad request' => [400, ['error' => ['message' => 'fake-access-token']], 502, 'google_error', 'http_400'],
        ];
    }

    public function test_an_unreachable_google_is_a_google_error(): void
    {
        $this->connectGoogle();
        $this->google[self::SITES] = fn () => throw new ConnectionException('timed out');
        $site = $this->customer('firma', 'firma.com.tr');
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 502, 'google_error');
        $this->assertSame('unreachable', SearchConsoleSetting::current()->last_error);

        // The next good answer takes the note away.
        unset($this->google[self::SITES]);
        $this->cms('GET', '/status', $site)->assertOk();
        $this->assertNull(SearchConsoleSetting::current()->last_error);
    }

    public function test_a_site_has_its_own_quota(): void
    {
        $this->connectGoogle();
        $site = $this->customer('firma', 'firma.com.tr');
        foreach (range(1, 60) as $ignored) {
            $this->cms('GET', '/status', $site)->assertOk();
        }

        $this->assertError($this->cms('GET', '/status', $site), 429, 'rate_limited');
        $this->cms('GET', '/status', $this->customer('diger', 'diger.com.tr'))->assertOk();
    }

    public function test_the_body_limit_runs_before_the_signature(): void
    {
        $site = $this->customer('firma', 'firma.com.tr');

        $this->assertError($this->cms('POST', '/query', $site, str_repeat('x', 70 * 1024), 'wrong'), 422, 'validation_failed');
    }

    public function test_nothing_secret_is_logged(): void
    {
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged .= $event->message.json_encode($event->context);
        });
        $this->connectGoogle(['access_token' => null]);
        $this->google[self::TOKEN] = fn () => throw new ConnectionException('timed out');
        $site = $this->customer('firma', 'firma.com.tr');
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 502, 'google_error');

        $this->google[self::TOKEN] = fn () => Http::response(['error' => 'invalid_client'], 401);
        $this->assertError($this->cms('POST', '/query', $site, $this->ask()), 409, 'not_connected');

        $this->assertNoSecret($logged);
    }
}
