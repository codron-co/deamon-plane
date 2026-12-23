<?php

namespace Tests\Feature\SearchConsole;

use App\Models\SearchConsoleSetting;
use App\Models\Site;
use App\Services\SearchConsole\HostProofProbe;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SitePackages\SitePackageTestCase;

abstract class SearchConsoleTestCase extends SitePackageTestCase
{
    protected const SITES = 'https://www.googleapis.com/webmasters/v3/sites';

    protected const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    protected const TOKEN = 'https://oauth2.googleapis.com/token';

    /** Made-up values; every test may look for them where they must not be. */
    protected const SECRETS = ['fake-client-secret', 'fake-refresh-token', 'fake-access-token', 'fake-new-access-token'];

    /** @var array<string, string> host => the agent secret of the site that answers there */
    protected array $served = [];

    /** @var array<string, \Closure> host => answer to the proof request instead of a valid proof */
    protected array $hostAnswers = [];

    /** @var list<Request> proof requests that reached a host */
    protected array $probes = [];

    protected bool $resolverWorks = true;

    /** @var array<string, mixed> url (without the method) => answer or callback */
    protected array $google = [];

    /** @var list<string> */
    protected array $properties = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The real check asks DNS.
        $this->app->bind(HostProofProbe::class, fn (): HostProofProbe => new class($this->resolverWorks) extends HostProofProbe
        {
            public function __construct(private readonly bool $works) {}

            protected function resolverWorks(): bool
            {
                return $this->works;
            }
        });
        Http::fake(function (Request $request) {
            $url = $request->url();
            foreach ($this->google as $prefix => $answer) {
                if ($url === $prefix) {
                    return is_callable($answer) ? $answer($request) : Http::response($answer);
                }
            }
            if ($url === self::SITES) {
                return Http::response(['siteEntry' => array_map(static fn (string $property): array => ['siteUrl' => $property, 'permissionLevel' => 'siteOwner'], $this->properties)]);
            }

            return $this->agent($request);
        });
    }

    /** The CMS behind a host proves itself with its own secret; a host nobody serves does not exist. */
    private function agent(Request $request): mixed
    {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        if (parse_url($request->url(), PHP_URL_PATH) !== HostProofProbe::PATH || ! isset($this->served[$host])) {
            throw new ConnectionException('cURL error 6: Could not resolve host: '.$host);
        }
        $this->probes[] = $request;
        if (isset($this->hostAnswers[$host])) {
            return ($this->hostAnswers[$host])($request);
        }

        return Http::response(['proof' => hash_hmac('sha256', 'deamon-host-proof|'.$host.'|'.$request->data()['challenge'], $this->served[$host])]);
    }

    /** A site whose domain really is served by it. */
    protected function customer(string $slug, string $domain, array $attributes = []): Site
    {
        $site = $this->site($attributes + [
            'slug' => $slug,
            'name' => $slug,
            'primary_domain' => $domain,
            'agent_base_url' => 'https://'.$domain,
            'agent_secret_encrypted' => 'agent-secret-of-'.$slug,
        ]);
        $site->domains()->create(['domain' => $domain, 'is_primary' => true]);
        $site->domains()->create(['domain' => 'www.'.$domain, 'is_www' => true]);
        $this->served[$domain] = 'agent-secret-of-'.$slug;

        return $site;
    }

    protected function connectGoogle(array $attributes = []): SearchConsoleSetting
    {
        $settings = new SearchConsoleSetting;
        $settings->forceFill($attributes + [
            'client_id' => 'client-1.apps.googleusercontent.com',
            'client_secret' => 'fake-client-secret',
            'refresh_token' => 'fake-refresh-token',
            'access_token' => 'fake-access-token',
            'access_token_expires_at' => now()->addHour(),
            'account_email' => 'seo@example.test',
            'connected_at' => now(),
        ])->save();

        return $settings;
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

        return $this->call($method, '/internal/site/v1/search-console'.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function ask(array $extra = []): array
    {
        return $extra + [
            'start_date' => now()->subDays(28)->format('Y-m-d'),
            'end_date' => now()->subDay()->format('Y-m-d'),
            'dimensions' => ['page'],
            'row_limit' => 100,
            'start_row' => 0,
        ];
    }

    protected function queryUrl(string $property): string
    {
        return self::SITES.'/'.rawurlencode($property).'/searchAnalytics/query';
    }

    /**
     * Bodies of the calls to one address.
     *
     * @return list<array<string, mixed>>
     */
    protected function sent(string $url): array
    {
        return Http::recorded(static fn (Request $request): bool => $request->url() === $url)
            ->map(static fn (array $pair): array => $pair[0]->data())->values()->all();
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
}
