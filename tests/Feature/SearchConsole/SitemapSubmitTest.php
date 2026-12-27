<?php

namespace Tests\Feature\SearchConsole;

use App\Enums\OpsRole;
use App\Models\SearchConsoleSetting;
use App\Models\Site;
use App\Services\SearchConsole\SiteSearchConsole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class SitemapSubmitTest extends SearchConsoleTestCase
{
    private const URL = 'https://firma.com/sitemap.xml';

    private const PUT = self::SITES.'/sc-domain%3Afirma.com/sitemaps/https%3A%2F%2Ffirma.com%2Fsitemap.xml';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectGoogle();
        $this->properties = ['sc-domain:firma.com'];
        $this->site = $this->customer('firma', 'firma.com');
        $this->google[self::PUT] = fn () => Http::response('', 204);
    }

    public function test_a_site_submits_its_own_sitemap(): void
    {
        $list = self::SITES.'/sc-domain%3Afirma.com/sitemaps';
        $this->google[$list] = ['sitemap' => []];
        $this->cms('GET', '/sitemaps', $this->site)->assertOk();

        $this->submit()->assertOk()->assertExactJson(['ok' => true, 'submitted' => true]);

        $calls = $this->calls();
        $this->assertCount(1, $calls);
        $this->assertSame('PUT', $calls[0]->method());
        $this->assertSame('', $calls[0]->body());

        // The kept answer from before the submission is not shown any more.
        $this->cms('GET', '/sitemaps', $this->site)->assertOk();
        $this->assertCount(2, $this->sent($list));
    }

    public function test_other_addresses_are_refused(): void
    {
        $this->customer('baska', 'baska.com');
        foreach (['https://baska.com/sitemap.xml', 'https://firma.com/', 'https://firma.com/sitemap.xml?x=1', 'https://firma.com:8443/sitemap.xml', 'http://firma.com/sitemap.xml', 'https://firma.com/sitemap/tr.xml', 'https://a@firma.com/sitemap.xml'] as $url) {
            $this->assertError($this->submit($url), 422, 'validation_failed');
        }
        $this->assertError($this->cms('POST', '/sitemaps', $this->site, ['url' => self::URL, 'property' => 'sc-domain:baska.com']), 422, 'validation_failed');
        $this->assertSame([], $this->calls());
    }

    public function test_a_read_only_connection_keeps_reading_and_asks_for_a_new_one(): void
    {
        $this->google[self::PUT] = fn () => Http::response(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED', 'errors' => [['reason' => 'insufficientPermissions']], 'details' => [['reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT']]]], 403);

        $this->assertError($this->submit(), 409, 'write_not_allowed');
        $this->assertError($this->submit(), 409, 'write_not_allowed');
        $this->assertCount(1, $this->calls());
        $this->assertDatabaseHas('search_console_settings', ['last_error' => null, 'broken_at' => null]);
        $this->cms('GET', '/status', $this->site)->assertOk()->assertJsonPath('connected', true)->assertJsonPath('property', 'sc-domain:firma.com');
        $this->assertTrue(SiteSearchConsole::cannotWrite());

        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.search-console.edit'))->assertOk()->assertSee(__('search_console.account.read_only'));

        // Reconnecting starts clean.
        $this->travel(1)->minutes();
        SearchConsoleSetting::current()->forceFill(['connected_at' => now(), 'access_token_expires_at' => now()->addHour()])->save();
        $this->google[self::PUT] = fn () => Http::response('', 204);
        $this->submit()->assertOk();
    }

    public function test_daily_limit_counts_only_what_google_took(): void
    {
        $this->google[self::PUT] = fn () => Http::response('', 503);
        $this->assertError($this->submit(), 502, 'google_error');

        $this->google[self::PUT] = fn () => Http::response('', 204);
        for ($i = 0; $i < SiteSearchConsole::SITEMAP_SUBMITS_DAILY; $i++) {
            $this->submit()->assertOk();
        }
        $this->assertError($this->submit(), 429, 'rate_limited');
    }

    private function submit(string $url = self::URL): TestResponse
    {
        return $this->cms('POST', '/sitemaps', $this->site, ['url' => $url]);
    }

    /** @return list<Request> */
    private function calls(): array
    {
        return Http::recorded(static fn (Request $request): bool => $request->method() === 'PUT')
            ->map(static fn (array $pair): Request => $pair[0])->values()->all();
    }
}
