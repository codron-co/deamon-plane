<?php

namespace Tests\Feature\Themes;

use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Jobs\ThemeInstallJob;
use App\Jobs\ThemeUpdateJob;
use App\Models\GithubSetting;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Models\ThemeGitConnection;
use App\Services\GitHub\GitHubApiException;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The token a site gets opens the repo of its theme for reading and nothing else:
 * a site must not be able to read the other customers' themes with it.
 */
class ThemeCloneTokenTest extends TestCase
{
    use RefreshDatabase;

    private const REPO = 'acme/deamon-theme-beyaz';

    private const TOKENS = 'https://api.github.com/app/installations/2002/access_tokens';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        GithubSetting::factory()->withApp('2002')->create();
    }

    public function test_the_token_for_a_site_opens_one_repo_for_reading(): void
    {
        Http::fake([self::TOKENS => Http::response(['token' => 'ghs_narrow', 'repositories' => [['full_name' => 'Acme/deamon-theme-beyaz']]], 201)]);
        $connection = $this->connection();

        $this->assertSame('ghs_narrow', GitHubAppClient::fromConnection($connection)->mintCloneToken(self::REPO));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->data() === ['repositories' => ['deamon-theme-beyaz'], 'permissions' => ['contents' => 'read']]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function brokenRepos(): array
    {
        return ['empty' => [''], 'no owner' => ['deamon-theme-beyaz'], 'no name' => ['acme/'], 'too deep' => ['acme/a/b'], 'space' => ['acme/a b']];
    }

    #[DataProvider('brokenRepos')]
    public function test_without_a_repo_name_no_token_is_asked_for(string $repo): void
    {
        Http::fake();

        try {
            GitHubAppClient::fromConnection($this->connection())->mintCloneToken($repo);
            $this->fail('A token was made.');
        } catch (GitHubApiException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_refused_repo_does_not_fall_back_to_a_wide_token(): void
    {
        Http::fake([self::TOKENS => Http::response(['message' => 'There is at least one repository that does not exist'], 422)]);

        try {
            GitHubAppClient::fromConnection($this->connection())->mintCloneToken(self::REPO);
            $this->fail('A token was made.');
        } catch (GitHubApiException $exception) {
            $this->assertSame(422, $exception->status);
        }
        Http::assertSentCount(1);
    }

    public function test_a_token_for_other_repos_than_asked_is_thrown_away(): void
    {
        foreach ([[['full_name' => 'other/deamon-theme-beyaz']], [['full_name' => self::REPO], ['full_name' => 'acme/deamon-theme-kara']]] as $repositories) {
            Http::swap(new Factory);
            Http::fake([self::TOKENS => Http::response(['token' => 'ghs_other', 'repositories' => $repositories], 201)]);

            try {
                GitHubAppClient::fromConnection($this->connection())->mintCloneToken(self::REPO);
                $this->fail('The token was used.');
            } catch (GitHubApiException $exception) {
                $this->assertStringNotContainsString('ghs_other', $exception->getMessage());
            }
        }
    }

    public function test_plane_keeps_its_own_wide_token_for_the_catalog(): void
    {
        Http::fake([
            self::TOKENS => Http::response(['token' => 'ghs_wide'], 201),
            'https://api.github.com/installation/repositories*' => Http::response(['repositories' => []]),
        ]);

        GitHubAppClient::fromConnection($this->connection())->listThemeRepos();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKENS && $request->data() === []);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer ghs_wide'));
    }

    public function test_no_public_method_hands_out_the_wide_token(): void
    {
        $public = array_map(static fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(GitHubAppClient::class))->getMethods(ReflectionMethod::IS_PUBLIC));

        $this->assertSame(['mintCloneToken'], array_values(array_filter($public, static fn (string $name): bool => str_contains(strtolower($name), 'token'))));
    }

    public function test_install_and_update_send_the_site_the_narrow_token(): void
    {
        $installation = $this->installation();
        Http::fake([
            self::TOKENS => fn (Request $request) => Http::response(['token' => $request->data() === [] ? 'ghs_wide' : 'ghs_narrow'], 201),
            'https://shop.example.test/*' => Http::response(['ok' => true, 'theme_id' => 'beyaz', 'sha' => 'abc123', 'ref' => 'main']),
        ]);

        ThemeInstallJob::dispatchSync((string) $installation->id);
        ThemeUpdateJob::dispatchSync((string) $installation->id);

        foreach (['install', 'update'] as $path) {
            Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/themes/'.$path)
                && $request['repo'] === self::REPO && $request['clone_token'] === 'ghs_narrow');
        }
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://shop.') && str_contains($request->body(), 'ghs_wide'));
    }

    public function test_a_refused_token_marks_the_installation_and_sends_the_site_nothing(): void
    {
        $installation = $this->installation();
        Http::fake([self::TOKENS => Http::response([], 422)]);

        foreach ([ThemeInstallJob::class, ThemeUpdateJob::class] as $job) {
            $installation->forceFill(['status' => ThemeInstallationStatus::Active, 'last_error' => null])->save();
            $job::dispatchSync((string) $installation->id);

            $installation->refresh();
            $this->assertSame(ThemeInstallationStatus::Error, $installation->status);
            $this->assertSame(__('sites.theme_flash.clone_token_refused', ['repo' => self::REPO, 'status' => 422]), $installation->last_error);
        }
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://shop.'));
    }

    private function connection(): ThemeGitConnection
    {
        return ThemeGitConnection::query()->first() ?? ThemeGitConnection::factory()->githubApp('2002')->connected()->create();
    }

    private function installation(): SiteThemeInstallation
    {
        $site = Site::factory()->withSecrets()->create(['status' => SiteStatus::Active, 'primary_domain' => 'shop.example.test']);
        $theme = Theme::factory()->publicCatalog()->create([
            'theme_id' => 'beyaz', 'repo_full_name' => self::REPO, 'latest_sha' => 'abc123', 'theme_git_connection_id' => $this->connection()->id,
        ]);

        return SiteThemeInstallation::factory()->create(['site_id' => $site->id, 'theme_id' => $theme->id, 'ref' => 'main', 'is_active' => false]);
    }
}
