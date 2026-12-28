<?php

namespace Tests\Feature\SeoPro;

use App\Models\SeoProCall;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Services\SearchConsole\HostProofProbe;
use App\Services\SitePackages\SiteAgreementManager;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SitePackages\SitePackageTestCase;

abstract class SeoProTestCase extends SitePackageTestCase
{
    protected const DATA = 'https://api.dataforseo.com/v3/';

    protected const KEYWORDS = self::DATA.'dataforseo_labs/google/keyword_ideas/live';

    protected const RANK = self::DATA.'serp/google/organic/live/advanced';

    protected const TASK_POST = self::DATA.'serp/google/organic/task_post';

    protected const TASK_GET = self::DATA.'serp/google/organic/task_get/advanced/';

    protected const TASK_ID = '12281200-1535-0066-0000-a1b2c3d4e5f6';

    protected const MAPS = self::DATA.'serp/google/maps/live/advanced';

    protected const SUMMARY = self::DATA.'backlinks/summary/live';

    protected const BACKLINKS = self::DATA.'backlinks/backlinks/live';

    protected const OPENAI = 'https://api.openai.com/v1/responses';

    protected const GEMINI = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent';

    protected const ANTHROPIC = 'https://api.anthropic.com/v1/messages';

    protected const PERPLEXITY = 'https://api.perplexity.ai/v1/agent';

    protected const PAGESPEED = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** Made-up values; every test may look for them where they must not be. */
    protected const SECRETS = ['fake-login@example.test', 'fake-dataforseo-secret', 'fake-openai-secret', 'fake-gemini-secret', 'fake-anthropic-secret', 'fake-perplexity-secret', 'fake-pagespeed-secret'];

    /** @var array<string, string> host => the agent secret of the site that answers there */
    protected array $served = [];

    /** @var array<string, mixed> address without its query => answer or callback */
    protected array $api = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->app->bind(HostProofProbe::class, fn (): HostProofProbe => new class extends HostProofProbe
        {
            protected function resolverWorks(): bool
            {
                return true;
            }
        });
        Http::fake(function (Request $request) {
            $url = explode('?', $request->url())[0];
            if (isset($this->api[$url])) {
                return is_callable($this->api[$url]) ? ($this->api[$url])($request) : Http::response($this->api[$url]);
            }
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (parse_url($url, PHP_URL_PATH) === HostProofProbe::PATH && isset($this->served[$host])) {
                return Http::response(['proof' => HostProofProbe::proof($this->served[$host], $host, $request->data()['challenge'])]);
            }

            throw new ConnectionException('cURL error 6: Could not resolve host: '.$host);
        });
    }

    /**
     * A site with the add-on whose domain really is served by it.
     *
     * @param  int|false|null  $live  credits of the live pool; false = the same as the general ones
     */
    protected function customer(string $slug = 'firma', string $domain = 'firma.com.tr', ?int $credits = 500, bool $proven = true, int|false|null $live = false): Site
    {
        $site = $this->site(['slug' => $slug, 'name' => $slug, 'primary_domain' => $domain, 'agent_base_url' => 'https://'.$domain, 'agent_secret_encrypted' => 'agent-secret-of-'.$slug]);
        $site->domains()->create(['domain' => $domain, 'is_primary' => true]);
        if ($proven) {
            $this->served[$domain] = 'agent-secret-of-'.$slug;
        }
        SiteAddon::query()->where('slug', 'seo-pro')->sole()->update(['module_limits' => ['seo-pro' => ['credits_monthly' => $credits, 'live_credits_monthly' => $live === false ? $credits : $live]]]);
        $this->agree($site);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('seo-pro'), [], null, null);

        return $site->fresh();
    }

    /** Every provider with a made-up key. */
    protected function configure(float $cap = 5, ?float $siteCap = null): void
    {
        SeoProSetting::query()->whereKey(1)->update(['daily_cap_usd' => $cap, 'site_daily_cap_usd' => $siteCap ?? $cap]);
        foreach (SeoProProvider::SLUGS as $slug) {
            SeoProProvider::query()->create(['slug' => $slug, 'enabled' => true, 'secret' => 'fake-'.$slug.'-secret'] + ($slug === 'dataforseo' ? ['login' => 'fake-login@example.test'] : []));
        }
    }

    /**
     * A signed call of the CMS.
     *
     * @param  array<string, mixed>|string|null  $payload
     */
    protected function cms(string $method, string $uri, Site $site, array|string|null $payload = null, ?string $secret = null): TestResponse
    {
        $body = is_array($payload) ? (string) json_encode($payload) : (string) $payload;
        $signed = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body);

        return $this->call($method, '/internal/site/v1/seo-pro'.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    /** @param  array<string, mixed>  $extra */
    protected function rank(Site $site, array $extra = []): TestResponse
    {
        return $this->cms('POST', '/rank', $site, $extra + ['request_id' => (string) Str::uuid(), 'keyword' => 'çelik silo', 'device' => 'desktop']);
    }

    /**
     * The answer to task_post, or to task_get for a task that is not ready.
     *
     * @return array<string, mixed>
     */
    protected function task(int $code = 20100, ?float $cost = 0.0066): array
    {
        return ['status_code' => 20000, 'cost' => $cost, 'tasks' => [['id' => self::TASK_ID, 'status_code' => $code, 'cost' => $cost, 'result' => null]]];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function data(array $items = [], float $cost = 0.022, array $result = [], int $code = 20000): array
    {
        return ['status_code' => 20000, 'cost' => $cost, 'tasks' => [['status_code' => $code, 'cost' => $cost, 'result' => $code === 20000 ? [$result + ['items' => $items]] : null]]];
    }

    /** @return array<string, mixed> */
    protected function organic(int $rank, string $url, string $title = 'Başlık'): array
    {
        return ['type' => 'organic', 'rank_group' => $rank, 'rank_absolute' => $rank + 3, 'domain' => parse_url($url, PHP_URL_HOST), 'url' => $url, 'title' => $title];
    }

    /**
     * Bodies of the calls to one address.
     *
     * @return list<mixed>
     */
    protected function sent(string $url): array
    {
        return Http::recorded(static fn (Request $request): bool => explode('?', $request->url())[0] === $url)
            ->map(static fn (array $pair): mixed => $pair[0]->data())->values()->all();
    }

    protected function assertError(TestResponse $answer, int $status, string $error): void
    {
        $answer->assertStatus($status)->assertJsonPath('ok', false)->assertJsonPath('error', $error);
        $this->assertSame(['ok', 'error', 'message'], array_keys($answer->json()));
        $this->assertNotSame('', $answer->json('message'));
        $this->assertNoSecret((string) $answer->getContent());
    }

    protected function assertNoSecret(string $text): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    protected function lastCall(): SeoProCall
    {
        return SeoProCall::query()->latest('id')->firstOrFail();
    }
}
