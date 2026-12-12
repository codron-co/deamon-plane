<?php

namespace Tests\Feature\Sites;

use App\Enums\Channel;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\SiteStatus;
use App\Jobs\FillThemeDataJob;
use App\Models\CoolifySetting;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Services\Agent\SiteHealthChecker;
use App\Services\Coolify\Dto\CoolifyDeployment;
use App\Services\Sites\ChannelSwitcher;
use App\Services\Sites\ThemeDataVolume;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Persistent theme-data volume on existing sites: added without a deploy, filled once
 * the site reports it mounted (docs/runbooks/theme-data-volume.md).
 */
class ThemeDataVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const MOUNT = '/var/www/html/storage/app/theme-data';

    /** @var array<string, list<array{name: string, mount_path: string}>> app uuid => volumes */
    private array $storages = [];

    /** @var array<string, string> app uuid => build pack */
    private array $packs = [];

    /** @var array<string, mixed>|null theme_data in the CMS health */
    private ?array $themeData = ['mounted' => true, 'writable' => true, 'package' => 'git'];

    private string $activeTheme = 'izyem';

    private int $healthStatus = 200;

    /** data-install reaches the container that is about to go: ok, but not on the volume. */
    private bool $oldContainerAnswers = false;

    /** @var array<string, array{0: array<string, mixed>, 1: int}> theme id => data-install answer */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        CoolifySetting::factory()->create(['base_url' => 'https://coolify.test', 'api_token' => 'test-coolify-token']);
        $this->fakeHttp();
    }

    public function test_attach_is_a_dry_run_by_default(): void
    {
        $site = $this->site('alpha-one');

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one'])
            ->expectsOutputToContain('would_add')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertNothingWritten();
        $this->assertNull($site->fresh()->theme_data_fill_pending_at);
    }

    public function test_attach_adds_the_volume_once_and_never_deploys(): void
    {
        $site = $this->site('alpha-one');

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one', '--apply' => true])
            ->expectsOutputToContain('added')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/applications/'.$site->coolify_app_uuid.'/storages')
            && $r->data() === ['type' => 'persistent', 'name' => 'deamon-theme-data', 'mount_path' => self::MOUNT]);
        $pending = $site->fresh()->theme_data_fill_pending_at;
        $this->assertNotNull($pending);
        $this->assertTrue($site->auditLogs()->where('action', 'site.theme_data_volume_added')->exists());

        $this->travel(5)->minutes();
        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one', '--apply' => true])
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();

        $this->assertCount(1, $this->writes());
        $this->assertTrue($pending->equalTo($site->fresh()->theme_data_fill_pending_at));
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/deploy'));
    }

    public function test_attach_all_skips_what_must_not_get_the_volume_and_says_why(): void
    {
        $this->site('ready');
        $this->site('old-image', themeData: null);
        $compose = $this->site('compose-app');
        $this->packs[$compose->coolify_app_uuid] = 'dockercompose';
        $this->site('gone')->forceFill(['status' => SiteStatus::Archived])->save();
        $this->site('beta-site', Channel::Beta);

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', '--all' => true, '--channel' => 'alpha', '--apply' => true])
            ->expectsOutputToContain('3 site(s): added 1, cms_too_old 1, marked 1')
            ->assertSuccessful();

        $this->assertCount(1, $this->writes());
        $this->assertNull(Site::query()->where('slug', 'old-image')->first()?->theme_data_fill_pending_at);
    }

    public function test_one_failing_app_does_not_stop_the_fleet(): void
    {
        $broken = $this->site('a-broken');
        unset($this->packs[$broken->coolify_app_uuid]);
        $this->site('b-fine');

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', '--all' => true, '--apply' => true])
            ->expectsOutputToContain('2 site(s): added 1, error 1')
            ->assertFailed();
    }

    public function test_a_site_or_all_is_required(): void
    {
        $this->site('alpha-one');

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', '--apply' => true])->assertExitCode(2);
        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one', '--all' => true])->assertExitCode(2);
        $this->assertNothingWritten();
    }

    public function test_a_volume_that_is_there_without_a_mark_only_gets_the_mark(): void
    {
        $site = $this->site('alpha-one');
        $this->storages[$site->coolify_app_uuid][] = ['name' => 'by-hand', 'mount_path' => self::MOUNT];

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one'])
            ->expectsOutputToContain('would_mark')
            ->doesntExpectOutputToContain('nothing to do')
            ->assertSuccessful();
        $this->assertNull($site->fresh()->theme_data_fill_pending_at);

        $this->artisan('ops:theme-data-volume', ['action' => 'attach', 'site' => 'alpha-one', '--apply' => true])
            ->expectsOutputToContain('marked')
            ->assertSuccessful();
        $this->assertNotNull($site->fresh()->theme_data_fill_pending_at);
        $this->assertNothingWritten();
    }

    public function test_the_health_poll_queues_the_fill_once_the_volume_is_mounted(): void
    {
        Queue::fake();
        $this->themeData = ['mounted' => false, 'writable' => true, 'package' => 'git'];
        $waiting = $this->site('waiting', pending: true);
        $other = $this->site('other');

        $this->poll($waiting);
        Queue::assertNotPushed(FillThemeDataJob::class);

        // Deployed, by whatever: nothing but the CMS answer changes.
        $this->themeData['mounted'] = true;
        $this->poll($waiting);
        $this->poll($waiting);
        $this->poll($other);
        Queue::assertPushed(FillThemeDataJob::class, 1);
        Queue::assertPushed(FillThemeDataJob::class, fn (FillThemeDataJob $job): bool => $job->siteId === (string) $waiting->id && $job->delay !== null);

        // Still pending half an hour later (CMS was busy): one more try, then silence once filled.
        $this->travel(ThemeDataVolume::RETRY_MINUTES + 1)->minutes();
        Cache::forget('laravel_unique_job:'.FillThemeDataJob::class.':theme-data-fill-'.$waiting->id);
        $this->poll($waiting);
        Queue::assertPushed(FillThemeDataJob::class, 2);

        $waiting->fresh()->forceFill(['theme_data_fill_pending_at' => null, 'theme_data_filled_at' => now()])->save();
        $this->travel(ThemeDataVolume::RETRY_MINUTES + 1)->minutes();
        $this->poll($waiting);
        Queue::assertPushed(FillThemeDataJob::class, 2);
    }

    public function test_an_unreachable_site_is_not_filled_from_its_last_known_state(): void
    {
        Queue::fake();
        $site = $this->site('waiting', pending: true);
        $this->healthStatus = 500;

        $this->poll($site);

        $this->assertTrue($site->fresh()->reportedThemeData()['mounted'] ?? false);
        Queue::assertNotPushed(FillThemeDataJob::class);
    }

    /** Channel switches finish outside CoolifyDeploymentSync; the poll after it fills. */
    public function test_a_channel_switch_deploy_ends_in_one_fill(): void
    {
        $this->themeData = ['mounted' => false, 'writable' => true, 'package' => 'git'];
        $site = $this->site('alpha-one', pending: true);
        $site->forceFill(['status' => SiteStatus::Deploying, 'desired_channel' => Channel::Beta])->save();
        $deployment = Deployment::factory()->create([
            'site_id' => $site->id,
            'status' => DeploymentStatus::InProgress,
            'trigger' => DeploymentTrigger::ChannelSwitch,
            'channel' => Channel::Beta,
            'coolify_deployment_uuid' => 'dep-switch',
            'finished_at' => null,
        ]);

        app(ChannelSwitcher::class)->applyRemoteDeployment($deployment, CoolifyDeployment::fromArray(['uuid' => 'dep-switch', 'status' => 'finished']));
        $this->assertSame(Channel::Beta, $site->fresh()->channel);
        $this->themeData['mounted'] = true;

        // Sync queue: the job runs inside the poll that queued it.
        $this->poll($site);
        $this->poll($site);

        $this->assertSame([['theme_id' => 'izyem', 'only_if_missing' => true]], $this->dataInstalls());
        $this->assertNull($site->fresh()->theme_data_fill_pending_at);
        $this->assertNotNull($site->fresh()->theme_data_filled_at);
    }

    public function test_the_fill_asks_for_every_installed_theme_without_overwriting(): void
    {
        $site = $this->site('alpha-one', pending: true);
        $this->install($site, 'izyem');
        $this->install($site, 'izyem-old');
        $this->install($site, 'default');

        (new FillThemeDataJob((string) $site->id))->handle(app(ThemeDataVolume::class));

        $this->assertSame([
            ['theme_id' => 'izyem', 'only_if_missing' => true],
            ['theme_id' => 'izyem-old', 'only_if_missing' => true],
        ], $this->dataInstalls());
        $site->refresh();
        $this->assertNull($site->theme_data_fill_pending_at);
        $this->assertNotNull($site->theme_data_filled_at);
        $this->assertNull($site->theme_data_fill_error);

        // Once: the next deploy's job has nothing to do.
        (new FillThemeDataJob((string) $site->id))->handle(app(ThemeDataVolume::class));
        $this->assertCount(2, $this->dataInstalls());
    }

    public function test_a_theme_without_a_source_is_recorded_and_listed_not_skipped_silently(): void
    {
        $this->activeTheme = 'zip-theme';
        $this->answers['zip-theme'] = [['ok' => false, 'error' => 'data_package_missing', 'message' => 'sync.json yok'], 422];
        // Uploaded in the site's admin: no Plane installation row.
        $site = $this->site('alpha-one', pending: true);

        $this->artisan('ops:theme-data-volume', ['action' => 'fill', 'site' => 'alpha-one', '--apply' => true])
            ->expectsOutputToContain('no_source')
            ->assertSuccessful();

        $site->refresh();
        $this->assertNull($site->theme_data_fill_pending_at);
        $this->assertStringContainsString('zip-theme', (string) $site->theme_data_fill_error);
        $this->assertSame(['zip-theme'], $site->auditLogs()->where('action', 'site.theme_data_filled')->first()?->after['no_source']);

        $this->artisan('ops:theme-data-volume', ['action' => 'status', '--all' => true])
            ->expectsOutputToContain('! No package on the site for: zip-theme')
            ->assertSuccessful();
    }

    public function test_the_fill_waits_for_the_deploy_that_mounts_the_volume(): void
    {
        $this->themeData = ['mounted' => false, 'writable' => true, 'package' => 'git'];
        $site = $this->site('alpha-one', pending: true);

        (new FillThemeDataJob((string) $site->id))->handle(app(ThemeDataVolume::class));

        $this->assertSame([], $this->dataInstalls());
        $this->assertNotNull($site->fresh()->theme_data_fill_pending_at);
    }

    public function test_a_locked_cms_keeps_the_site_pending_with_the_reason(): void
    {
        $this->answers['izyem'] = [['ok' => false, 'error' => 'theme_sync_locked', 'retryable' => true], 409];
        $site = $this->site('alpha-one', pending: true);

        (new FillThemeDataJob((string) $site->id))->handle(app(ThemeDataVolume::class));
        $site->refresh();
        $this->assertNotNull($site->theme_data_fill_pending_at);
        $this->assertStringContainsString('izyem', (string) $site->theme_data_fill_error);

        unset($this->answers['izyem']);
        $this->artisan('ops:theme-data-volume', ['action' => 'fill', '--all' => true, '--apply' => true])
            ->expectsOutputToContain('1 site(s): filled 1')
            ->assertSuccessful();
        $this->assertNull($site->fresh()->theme_data_fill_pending_at);
        $this->assertNull($site->fresh()->theme_data_fill_error);
    }

    public function test_an_answer_from_the_old_container_does_not_count_as_filled(): void
    {
        $this->oldContainerAnswers = true;
        $site = $this->site('alpha-one', pending: true);

        // Sync queue: the poll runs the fill.
        $this->poll($site);
        $this->assertCount(1, $this->dataInstalls());
        $site->refresh();
        $this->assertNotNull($site->theme_data_fill_pending_at);
        $this->assertNull($site->theme_data_filled_at);
        $this->assertStringContainsString('package=git', (string) $site->theme_data_fill_error);
        $this->assertFalse($site->auditLogs()->where('action', 'site.theme_data_filled')->exists());

        // The old container is gone: a later poll fills for real.
        $this->oldContainerAnswers = false;
        $this->travel(ThemeDataVolume::RETRY_MINUTES + 1)->minutes();
        $this->poll($site);
        $this->assertCount(2, $this->dataInstalls());
        $this->assertNull($site->fresh()->theme_data_fill_pending_at);
        $this->assertNull($site->fresh()->theme_data_fill_error);
    }

    public function test_a_legacy_combined_theme_counts_as_filled(): void
    {
        $this->oldContainerAnswers = true; // nothing is copied
        $this->themeData = ['mounted' => true, 'writable' => true, 'package' => 'theme'];
        $site = $this->site('alpha-one', pending: true);

        $this->poll($site);

        $this->assertNull($site->fresh()->theme_data_fill_pending_at);
    }

    public function test_a_root_owned_volume_is_reported(): void
    {
        $this->themeData = ['mounted' => true, 'writable' => false, 'package' => 'git'];
        $site = $this->site('alpha-one', pending: true);

        $this->artisan('ops:theme-data-volume', ['action' => 'fill', 'site' => 'alpha-one', '--apply' => true])
            ->expectsOutputToContain('not writable')
            ->assertFailed();
        $this->assertNotNull($site->fresh()->theme_data_fill_pending_at);
    }

    /**
     * @param  array<string, mixed>|null|false  $themeData  stored health; false = what the CMS answers
     */
    private function site(string $slug, Channel $channel = Channel::Alpha, array|false|null $themeData = false, bool $pending = false): Site
    {
        $uuid = str_pad(preg_replace('/[^a-z0-9]/', '', $slug), 24, '0');
        $this->packs[$uuid] = 'dockerimage';
        $this->storages[$uuid] = [['name' => $uuid.'-deamon-themes', 'mount_path' => '/var/www/html/themes']];
        $themeData = $themeData === false ? $this->themeData : $themeData;

        $site = Site::factory()->withSecrets()->create([
            'slug' => $slug,
            'channel' => $channel,
            'status' => SiteStatus::Active,
            'primary_domain' => $slug.'.example.test',
            'agent_base_url' => 'https://'.$slug.'.example.test',
            'coolify_app_uuid' => $uuid,
            'last_health_payload' => array_filter([
                'ok' => true,
                'active_theme_id' => $this->activeTheme,
                'theme_data' => $themeData,
            ], static fn (mixed $value): bool => $value !== null),
        ]);

        if ($pending) {
            $site->forceFill(['theme_data_fill_pending_at' => now()])->save();
        }

        return $site;
    }

    private function install(Site $site, string $themeId): void
    {
        SiteThemeInstallation::factory()->create([
            'site_id' => $site->id,
            'theme_id' => Theme::factory()->publicCatalog()->create(['theme_id' => $themeId])->id,
        ]);
    }

    /** What CheckSiteHealthJob does on every turn. */
    private function poll(Site $site): void
    {
        app(SiteHealthChecker::class)->check(Site::query()->findOrFail($site->id));
    }

    private function fakeHttp(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (preg_match('#^https://coolify\.test/api/v1/applications/([a-z0-9]+)(/storages)?$#', $url, $m) === 1) {
                $uuid = $m[1];
                if (! isset($this->packs[$uuid])) {
                    return Http::response(['message' => 'Not found.'], 404);
                }
                if (! isset($m[2])) {
                    return Http::response(['uuid' => $uuid, 'build_pack' => $this->packs[$uuid]], 200);
                }
                if ($request->method() === 'POST') {
                    // Coolify prefixes the name with the app uuid.
                    $this->storages[$uuid][] = ['name' => $uuid.'-'.$request->data()['name'], 'mount_path' => (string) $request->data()['mount_path']];

                    return Http::response(['uuid' => 'vol-1'], 201);
                }

                return Http::response(['persistent_storages' => $this->storages[$uuid], 'file_storages' => []], 200);
            }

            if (str_ends_with($url, '/internal/control/v1/health')) {
                if ($this->healthStatus !== 200) {
                    return Http::response([], $this->healthStatus);
                }

                return Http::response(array_filter([
                    'deamon_version' => '1.2.133',
                    'queue_ok' => true,
                    'active_theme_id' => $this->activeTheme,
                    'theme_data' => $this->themeData,
                ], static fn (mixed $value): bool => $value !== null), 200);
            }

            if (str_ends_with($url, '/internal/control/v1/themes/data-install')) {
                $themeId = (string) json_decode($request->body(), true)['theme_id'];
                if ($themeId === $this->activeTheme && ! isset($this->answers[$themeId]) && ! $this->oldContainerAnswers && $this->themeData !== null) {
                    $this->themeData['package'] = 'installed';
                }
                [$body, $status] = $this->answers[$themeId] ?? [['ok' => true, 'theme_id' => $themeId, 'changed' => true], 200];

                return Http::response($body, $status);
            }

            return Http::response([], 200);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dataInstalls(): array
    {
        return Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/themes/data-install'))
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true))
            ->values()
            ->all();
    }

    /**
     * @return list<Request>
     */
    private function writes(): array
    {
        return Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'https://coolify.test') && $r->method() !== 'GET')
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame([], $this->writes());
    }
}
