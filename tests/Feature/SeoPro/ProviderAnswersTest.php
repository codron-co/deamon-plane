<?php

namespace Tests\Feature\SeoPro;

use App\Models\SeoProProvider;
use App\Models\Site;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** What goes to each provider and what of its answer reaches a site. */
class ProviderAnswersTest extends SeoProTestCase
{
    private Site $firma;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure();
        $this->firma = $this->customer();
    }

    public function test_the_rank_is_the_first_organic_result_on_the_own_host(): void
    {
        $this->api[self::RANK] = $this->data([
            ['type' => 'paid', 'rank_group' => 1, 'url' => 'https://firma.com.tr/reklam', 'title' => 'Reklam'],
            $this->organic(12, 'https://firma.com.tr/ikinci'),
            $this->organic(1, 'https://firma.com.tr.evil.com/'),
            $this->organic(2, 'https://blog.firma.com.tr/'),
            $this->organic(3, 'javascript:alert(1)'),
            $this->organic(4, 'https://user:pass@firma.com.tr/'),
            $this->organic(7, 'https://WWW.firma.com.tr/silo', "Çelik\n<b>Silo</b>\u{0000}"),
            'junk',
            ['type' => 'organic', 'rank_group' => 'x', 'url' => 'https://firma.com.tr/'],
            ['type' => 'organic', 'rank_group' => 101, 'url' => 'https://firma.com.tr/'],
        ], result: ['item_types' => ['organic', 'local_pack', 'ai_overview', '<script>', 5]]);

        $answer = $this->rank($this->firma, ['keyword' => '  %50 indirim  c++ ', 'device' => 'mobile'])->assertOk();
        $answer->assertJsonPath('position', 7)->assertJsonPath('url', 'https://WWW.firma.com.tr/silo')->assertJsonPath('title', 'Çelik <b>Silo</b>')
            ->assertJsonPath('features', ['local_pack', 'ai_overview'])
            ->assertJsonPath('top.0', ['position' => 1, 'domain' => 'firma.com.tr.evil.com', 'url' => 'https://firma.com.tr.evil.com/', 'title' => 'Başlık']);
        $this->assertSame([1, 2, 7, 12], array_column($answer->json('top'), 'position'));
        $this->assertSame(['ok', 'position', 'url', 'title', 'top', 'features', 'checked_at', 'credits', 'pool'], array_keys($answer->json()));
        $this->assertSame([['keyword' => '%2550 indirim c%2B%2B', 'location_code' => 2792, 'language_code' => 'tr', 'device' => 'mobile', 'os' => 'android', 'depth' => 100]], $this->sent(self::RANK)[0]);
        Http::assertSent(fn (Request $request): bool => $request->url() !== self::RANK || $request->hasHeader('Authorization', 'Basic '.base64_encode('fake-login@example.test:fake-dataforseo-secret')));
    }

    public function test_no_results_is_an_answer_and_not_an_error(): void
    {
        $this->api[self::RANK] = $this->data(code: 40102);
        $this->rank($this->firma)->assertOk()->assertJsonPath('position', null)->assertJsonPath('top', [])->assertJsonPath('credits.used', 1);
    }

    public function test_keywords_are_typed_and_cut(): void
    {
        $month = fn (int $year, int $month, mixed $volume): array => ['year' => $year, 'month' => $month, 'search_volume' => $volume];
        $this->api[self::KEYWORDS] = $this->data([
            ['keyword' => 'çelik silo', 'keyword_info' => ['search_volume' => 720, 'cpc' => 1.25, 'competition' => 0.4, 'competition_level' => 'MEDIUM', 'monthly_searches' => [$month(2026, 11, 800), $month(2026, 10, 700), $month(2026, 13, 1), $month(2026, 9, null)]]],
            ['keyword' => 'boş', 'keyword_info' => ['search_volume' => -5, 'cpc' => 'x', 'competition_level' => 'EXTREME', 'monthly_searches' => 'x']],
            ['keyword' => ['x']],
            ['keyword' => 'fazla'],
        ], 0.03);
        $answer = $this->cms('POST', '/keywords', $this->firma, ['request_id' => (string) Str::uuid(), 'seeds' => ['silo', 'silo ', 'çelik'], 'limit' => 3])->assertOk();
        $this->assertSame([
            ['keyword' => 'çelik silo', 'volume' => 720, 'cpc' => 1.25, 'competition' => 'medium', 'trend' => [['month' => '2026-10', 'volume' => 700], ['month' => '2026-11', 'volume' => 800]]],
            ['keyword' => 'boş', 'volume' => null, 'cpc' => null, 'competition' => null, 'trend' => []],
        ], $answer->json('rows'));
        $answer->assertJsonPath('credits.used', 5);
        $this->assertSame([['keywords' => ['silo', 'çelik'], 'location_code' => 2792, 'language_code' => 'tr', 'limit' => 3]], $this->sent(self::KEYWORDS)[0]);
        $this->assertSame(30000, $this->lastCall()->cost_micros);
    }

    public function test_a_map_point_is_matched_by_place_or_by_name(): void
    {
        $place = fn (int $rank, string $title, ?string $id): array => ['type' => 'maps_search', 'rank_group' => $rank, 'title' => $title, 'place_id' => $id, 'rating' => ['value' => 4.6, 'votes_count' => 31], 'domain' => 'www.x.com'];
        $this->api[self::MAPS] = $this->data([
            ['type' => 'maps_paid_item', 'rank_group' => 1, 'title' => 'IŞIK İNŞAAT'],
            $place(1, 'Başka', 'ChIJ-one'), $place(2, 'IŞIK İNŞAAT', 'ChIJ-two'), $place(3, 'Işık İnşaat', 'ChIJ-three'),
            ['rating' => ['value' => 99, 'votes_count' => -1], 'domain' => 'x y', 'place_id' => '<b>'] + $place(4, 'Kötü', null),
            ...array_map(fn (int $rank): array => $place($rank, 'Firma '.$rank, 'ChIJ-'.$rank.'xx'), range(5, 40)),
        ], 0.002);
        $ask = fn (?string $id, ?string $name): TestResponse => $this->cms('POST', '/map-point', $this->firma, ['request_id' => (string) Str::uuid(), 'keyword' => 'inşaat', 'lat' => 37, 'lng' => 35.321, 'zoom' => 14, 'place_id' => $id, 'name' => $name])->assertOk();

        $answer = $ask(null, 'ışık inşaat')->assertJsonPath('position', 2);
        $this->assertCount(20, $answer->json('top'));
        $this->assertSame(['position' => 2, 'name' => 'IŞIK İNŞAAT', 'place_id' => 'ChIJ-two', 'rating' => 4.6, 'reviews' => 31, 'domain' => 'www.x.com'], $answer->json('top.1'));
        $this->assertSame(['position' => 4, 'name' => 'Kötü', 'place_id' => null, 'rating' => null, 'reviews' => null, 'domain' => null], $answer->json('top.3'));
        $ask('ChIJ-three', 'ışık inşaat')->assertJsonPath('position', 3);
        // Another branch with the same name is not this business.
        $ask('ChIJ-missing', 'ışık inşaat')->assertJsonPath('position', null);
        $ask('ChIJ-40xx', null)->assertJsonPath('position', 40);
        $this->assertSame('37.000000,35.321000,14z', $this->sent(self::MAPS)[0][0]['location_coordinate']);
    }

    public function test_backlinks_ask_for_the_own_host_only(): void
    {
        $this->api[self::SUMMARY] = ['status_code' => 20000, 'cost' => 0.024036, 'tasks' => [['status_code' => 20000, 'result' => [['backlinks' => 120, 'referring_domains' => 14, 'rank' => 33, 'broken_backlinks' => null]]]]];
        $link = fn (array $extra): array => $extra + ['domain_from' => 'haber.com', 'url_from' => 'https://haber.com/a', 'url_to' => 'https://www.firma.com.tr/', 'anchor' => null, 'dofollow' => true, 'first_seen' => '2019-01-21 18:17:01 +00:00', 'is_lost' => false];
        $this->api[self::BACKLINKS] = $this->data([
            $link([]),
            $link(['url_to' => 'https://rakip.com/']),
            $link(['url_from' => 'data:text/html,x']),
            $link(['anchor' => str_repeat('a', 900), 'dofollow' => 'yes', 'is_lost' => true, 'first_seen' => '2019-02-31']),
        ], 0.0276);
        $answer = $this->cms('POST', '/backlinks', $this->firma, ['request_id' => (string) Str::uuid(), 'limit' => 100])->assertOk();
        $answer->assertJsonPath('summary', ['backlinks' => 120, 'referring_domains' => 14, 'rank' => 33, 'broken' => null])->assertJsonPath('credits.used', 10);
        $this->assertCount(2, $answer->json('rows'));
        $this->assertSame(['domain' => 'haber.com', 'url_from' => 'https://haber.com/a', 'url_to' => 'https://www.firma.com.tr/', 'anchor' => null, 'dofollow' => true, 'first_seen' => '2019-01-21', 'lost' => false], $answer->json('rows.0'));
        $this->assertSame([300, false, true, null], [mb_strlen($answer->json('rows.1.anchor')), $answer->json('rows.1.dofollow'), $answer->json('rows.1.lost'), $answer->json('rows.1.first_seen')]);
        $this->assertSame(['firma.com.tr', 'firma.com.tr'], [$this->sent(self::SUMMARY)[0][0]['target'], $this->sent(self::BACKLINKS)[0][0]['target']]);
        $this->assertSame(51636, $this->lastCall()->cost_micros);

        // The first half is paid when the second fails.
        $this->api[self::BACKLINKS] = fn () => Http::response('', 500);
        $this->assertError($this->cms('POST', '/backlinks', $this->firma, ['request_id' => (string) Str::uuid(), 'limit' => 100]), 502, 'provider_error');
        $this->assertSame([24036, 'released'], [$this->lastCall()->cost_micros, $this->lastCall()->state]);
    }

    /** @return array<string, array{string, string, array<string, mixed>, list<string>, float}> */
    public static function engines(): array
    {
        $bad = ['type' => 'url_citation', 'url' => 'javascript:alert(1)', 'title' => 'x'];

        return [
            'openai' => ['openai', self::OPENAI, ['model' => 'gpt-6-luna-x', 'output' => [
                ['type' => 'web_search_call', 'action' => ['type' => 'search']],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Yanıt', 'annotations' => [$bad, ['type' => 'url_citation', 'url' => 'https://a.com/1', 'title' => 'A'], ['type' => 'url_citation', 'url' => 'https://a.com/1', 'title' => 'A']]]]],
            ], 'usage' => ['input_tokens' => 10000, 'output_tokens' => 800]], ['https://a.com/1'], 0.0114],
            'gemini' => ['gemini', self::GEMINI, ['candidates' => [['content' => ['parts' => [['text' => 'düşünce', 'thought' => true], ['text' => 'Yanıt']]], 'groundingMetadata' => [
                'webSearchQueries' => ['a', 'b'],
                'groundingChunks' => [
                    ['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'title' => 'a.com']],
                    ['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/def', 'title' => 'no domain here']],
                    ['web' => ['uri' => 'https://b.com/2', 'title' => 'b.com']],
                ],
            ]]], 'usageMetadata' => ['promptTokenCount' => 9000, 'toolUsePromptTokenCount' => 1000, 'candidatesTokenCount' => 700, 'thoughtsTokenCount' => 100]], ['https://a.com/', 'https://b.com/2'], 0.033],
            'anthropic' => ['anthropic', self::ANTHROPIC, ['content' => [
                ['type' => 'text', 'text' => 'Önce arayayım.'],
                ['type' => 'web_search_tool_result', 'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'unavailable']],
                ['type' => 'text', 'text' => 'Yanıt', 'citations' => [['type' => 'web_search_result_location', 'url' => 'https://a.com/1', 'title' => 'A']]],
            ], 'usage' => ['input_tokens' => 10000, 'output_tokens' => 800, 'server_tool_use' => ['web_search_requests' => 1]]], ['https://a.com/1'], 0.0114],
            'perplexity' => ['perplexity', self::PERPLEXITY, ['output' => [
                ['type' => 'search_results', 'results' => [['id' => 1, 'url' => 'https://a.com/1', 'title' => 'A'], ['id' => 2, 'url' => 'https://b.com/2', 'title' => 'B']]],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Yanıt [web:2]']]],
            ], 'usage' => ['cost' => ['total_cost' => 0.0071]]], ['https://b.com/2'], 0.0071],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $sources
     */
    #[DataProvider('engines')]
    public function test_an_engine_answers_with_its_sources(string $engine, string $url, array $body, array $sources, float $cost): void
    {
        $this->api[$url] = $body;
        $answer = $this->question($engine)->assertOk()->assertJsonPath('credits.used', 3);
        $this->assertSame(['ok', 'text', 'sources', 'model', 'checked_at', 'credits'], array_keys($answer->json()));
        $this->assertStringStartsWith('Yanıt', $answer->json('text'));
        $this->assertSame($sources, array_column($answer->json('sources'), 'url'));
        $this->assertSame(SeoProProvider::named($engine)->modelName(), $answer->json('model'));
        $this->assertEqualsWithDelta($cost * 1_000_000, $this->lastCall()->cost_micros, 1);

        $sent = (string) json_encode($this->sent($url)[0], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('En iyi silo?', $sent);
        // Which customer asks is nobody's business.
        $this->assertStringNotContainsString('firma', $sent);

        // Without text: no credits, but the cost stays and the account is not to blame.
        $this->api[$url] = array_intersect_key($body, ['usage' => 1, 'usageMetadata' => 1]);
        $this->assertError($this->question($engine), 502, 'no_answer');
        $this->assertSame([3, 'released'], [$this->cms('GET', '/status', $this->firma)->json('credits.used'), $this->lastCall()->state]);
        $this->assertGreaterThan(1000, $this->lastCall()->cost_micros);
        $this->assertNull(SeoProProvider::named($engine)->last_error);
    }

    public function test_thinking_leaves_room_for_the_answer(): void
    {
        foreach (['openai' => self::OPENAI, 'gemini' => self::GEMINI, 'anthropic' => self::ANTHROPIC, 'perplexity' => self::PERPLEXITY] as $engine => $url) {
            $this->api[$url] = [];
            $this->question($engine);
        }
        $this->assertSame([8000, 'low'], [$this->sent(self::OPENAI)[0]['max_output_tokens'], $this->sent(self::OPENAI)[0]['reasoning']['effort']]);
        $this->assertSame(['maxOutputTokens' => 8000, 'thinkingConfig' => ['thinkingLevel' => 'minimal']], $this->sent(self::GEMINI)[0]['generationConfig']);
        $this->assertSame([8000, ['type' => 'disabled']], [$this->sent(self::ANTHROPIC)[0]['max_tokens'], $this->sent(self::ANTHROPIC)[0]['thinking']]);
        $this->assertSame(8000, $this->sent(self::PERPLEXITY)[0]['max_output_tokens']);

        // Newer models refuse a request that switches thinking off.
        SeoProProvider::named('anthropic')->update(['model' => 'claude-sonnet-5-6']);
        $this->question('anthropic');
        $this->assertArrayNotHasKey('thinking', $this->sent(self::ANTHROPIC)[1]);
    }

    public function test_a_backlink_list_says_when_it_is_not_complete(): void
    {
        $this->api[self::SUMMARY] = $this->data();
        $rows = fn (int $count, string $to = 'https://firma.com.tr/'): array => array_map(fn (int $i): array => ['url_from' => 'https://a'.$i.'.com/', 'url_to' => $to], range(1, $count));
        $cases = [
            'full, no more' => [$rows(3), ['total_count' => 3], 20000, false],
            'full, more' => [$rows(3), ['total_count' => 90], 20000, true],
            'full, total unknown' => [$rows(3), [], 20000, true],
            'more than asked' => [$rows(4), ['total_count' => 4], 20000, true],
            'short' => [$rows(2), ['total_count' => 90], 20000, false],
            'row dropped' => [[...$rows(1), ...$rows(1, 'https://rakip.com/')], ['total_count' => 2], 20000, true],
            'junk dropped' => [[...$rows(1), 'junk'], ['total_count' => 2], 20000, true],
            'none' => [[], ['total_count' => 0], 20000, false],
        ];
        foreach ($cases as $name => [$items, $result, $code, $truncated]) {
            $this->api[self::BACKLINKS] = $this->data($items, 0.02, $result, $code);
            $answer = $this->cms('POST', '/backlinks', $this->firma, ['request_id' => (string) Str::uuid(), 'limit' => 3])->assertOk();
            $this->assertSame($truncated, $answer->json('truncated'), $name);
        }
        $partial = $this->data($rows(1), 0.02);
        $partial['tasks'][0]['status_code'] = 40106;
        $this->api[self::BACKLINKS] = $partial;
        $this->cms('POST', '/backlinks', $this->firma, ['request_id' => (string) Str::uuid(), 'limit' => 3])->assertOk()->assertJsonPath('truncated', true);
    }

    public function test_long_answers_are_cut_and_control_characters_go(): void
    {
        $notes = array_map(fn (int $i): array => ['type' => 'url_citation', 'url' => 'https://a.com/'.$i, 'title' => str_repeat('t', 999)], range(1, 30));
        $this->api[self::OPENAI] = ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => "Bir\r\niki\u{0007}\n".str_repeat('ş', 7000), 'annotations' => $notes]]]], 'usage' => []];
        $answer = $this->question('openai')->assertOk();
        $this->assertStringStartsWith("Bir\niki\nş", $answer->json('text'));
        $this->assertSame([6000, 20, 300], [mb_strlen($answer->json('text')), count($answer->json('sources')), mb_strlen($answer->json('sources.0.title'))]);
        // No token counts: the estimate stays.
        $this->assertSame(30000, $this->lastCall()->cost_micros);
    }

    public function test_anthropic_is_asked_again_without_a_country_it_does_not_know(): void
    {
        $this->api[self::ANTHROPIC] = fn (Request $request) => isset($request->data()['tools'][0]['user_location']['country'])
            ? Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'x']], 400)
            : Http::response(['content' => [['type' => 'text', 'text' => 'Yanıt']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        $this->question('anthropic')->assertOk();
        $this->assertCount(2, $this->sent(self::ANTHROPIC));
    }

    public function test_provider_errors_become_planes_own_codes(): void
    {
        foreach ([
            ['openai', self::OPENAI, 429, ['error' => ['type' => 'insufficient_quota', 'message' => 'secret text']], 'no_balance'],
            ['openai', self::OPENAI, 401, ['error' => ['code' => 'invalid_api_key', 'message' => 'Incorrect key fake-openai-secret']], 'key_refused'],
            ['gemini', self::GEMINI, 400, ['error' => ['status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]], 'key_refused'],
            ['anthropic', self::ANTHROPIC, 404, ['error' => ['type' => 'not_found_error']], 'not_found'],
            ['anthropic', self::ANTHROPIC, 429, ['error' => ['type' => 'rate_limit_error', 'details' => ['error_code' => 'enforced_spend_limit_reached']]], 'no_balance'],
            ['perplexity', self::PERPLEXITY, 429, ['error' => ['type' => 'overloaded']], 'quota'],
            ['perplexity', self::PERPLEXITY, 402, 'no json', 'no_balance'],
        ] as [$engine, $url, $status, $body, $code]) {
            $this->api[$url] = fn () => Http::response($body, $status);
            $answer = $this->question($engine);
            $this->assertError($answer, 502, 'provider_error');
            $this->assertStringNotContainsString('secret text', (string) $answer->getContent());
            $this->assertSame($code, SeoProProvider::named($engine)->last_error);
        }
        $this->cms('GET', '/status', $this->firma)->assertJsonPath('credits.used', 0);
    }

    public function test_page_speed_gives_scores_metrics_and_what_failed(): void
    {
        $audit = fn (string $id, mixed $score, array $extra = []): array => $extra + ['id' => $id, 'title' => 'T '.$id, 'description' => 'D', 'score' => $score];
        $this->api[self::PAGESPEED] = ['lighthouseResult' => [
            'categories' => ['performance' => ['score' => 0.57], 'accessibility' => ['score' => 1], 'best-practices' => ['score' => null], 'seo' => ['score' => 7]],
            'audits' => [
                'largest-contentful-paint' => $audit('largest-contentful-paint', 0.2, ['numericValue' => 4210.6]),
                'cumulative-layout-shift' => $audit('cumulative-layout-shift', 1, ['numericValue' => 0.01234567]),
                'total-blocking-time' => $audit('total-blocking-time', 1, ['numericValue' => 'x']),
                'a' => $audit('image-delivery-insight', 0.5, ['displayValue' => '120 KB']),
                'b' => $audit('meta-description', 0),
                'c' => $audit('passed', 1), 'd' => $audit('manual', null), 'e' => $audit('<script>', 0),
                ...array_map(fn (int $i): array => $audit('more-'.$i, 0.8), range(1, 40)),
            ],
        ]];
        $answer = $this->page('https://www.firma.com.tr/')->assertOk();
        $answer->assertJsonPath('scores', ['performance' => 57, 'accessibility' => 100, 'best_practices' => null, 'seo' => null])
            ->assertJsonPath('metrics', ['lcp_ms' => 4211, 'cls' => 0.0123, 'tbt_ms' => null, 'fcp_ms' => null, 'si_ms' => null])
            ->assertJsonPath('audits.0', ['id' => 'meta-description', 'title' => 'T meta-description', 'description' => 'D', 'score' => 0.0, 'display_value' => null])
            ->assertJsonPath('audits.1.display_value', '120 KB')
            ->assertJsonPath('credits.used', 0);
        $this->assertCount(30, $answer->json('audits'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::PAGESPEED)
            && str_contains($request->url(), '&category=PERFORMANCE&category=ACCESSIBILITY&category=BEST_PRACTICES&category=SEO')
            && $request->hasHeader('X-Goog-Api-Key', 'fake-pagespeed-secret') && ! str_contains($request->url(), 'secret'));
    }

    public function test_a_page_google_cannot_open_is_not_a_fault_of_the_provider(): void
    {
        foreach ([fn () => Http::response(['error' => ['code' => 500, 'message' => 'Lighthouse returned error: FAILED_DOCUMENT_REQUEST']], 500), ['lighthouseResult' => ['runtimeError' => ['code' => 'NO_FCP']]]] as $body) {
            $this->api[self::PAGESPEED] = $body;
            $answer = $this->page('https://firma.com.tr/');
            $this->assertError($answer, 502, 'provider_error');
            $this->assertStringContainsString('sayfa', (string) $answer->json('message'));
            $this->assertNull(SeoProProvider::named('pagespeed')->last_error);
        }
    }

    private function question(string $engine): TestResponse
    {
        return $this->cms('POST', '/ai-answer', $this->firma, ['request_id' => (string) Str::uuid(), 'engine' => $engine, 'question' => 'En iyi silo?']);
    }

    private function page(string $url): TestResponse
    {
        return $this->cms('POST', '/pagespeed', $this->firma, ['request_id' => (string) Str::uuid(), 'url' => $url, 'strategy' => 'mobile']);
    }
}
