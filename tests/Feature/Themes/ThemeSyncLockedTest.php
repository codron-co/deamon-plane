<?php

namespace Tests\Feature\Themes;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Enums\ThemeInstallationStatus;
use App\Jobs\ThemeInstallJob;
use App\Jobs\ThemeRollbackJob;
use App\Jobs\ThemeSyncAfterDeployJob;
use App\Jobs\ThemeUpdateJob;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteThemeInstallation;
use App\Models\Theme;
use App\Models\User;
use App\Services\Agent\ControlPlaneAgentContract;
use App\Services\Agent\ThemeAgentResult;
use App\Services\Themes\ThemeRolloutService;
use Database\Seeders\RoleSeeder;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * CMS (deamon PR #126) answers 409 `theme_sync_locked` (retryable) while another
 * theme sync or cleanup holds the site's lock. Queued theme jobs wait and ask
 * again instead of parking the installation in error; panel/MCP calls get a
 * message that says what to do.
 */
class ThemeSyncLockedTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://kilit.testdomain.tr';

    private const LOCKED = [
        'ok' => false,
        'error' => 'theme_sync_locked',
        'retryable' => true,
        'message' => 'Bu sitede başka bir tema senkronu ya da temizlik sürüyor; bitince yeniden deneyin.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
    }

    public function test_cms_409_body_is_read_as_a_retryable_sync_lock(): void
    {
        $result = ThemeAgentResult::fromCmsError(self::LOCKED, 409);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->isSyncLocked());
        $this->assertTrue($result->retryable);
        $this->assertSame(409, $result->httpStatus);
        $this->assertSame(__('agent.theme.sync_locked'), $result->safeMessage);

        $other = ThemeAgentResult::fromCmsError(['ok' => false, 'error' => 'theme_active'], 409);
        $this->assertFalse($other->isSyncLocked());
        $this->assertFalse($other->retryable);
    }

    public function test_update_job_is_released_and_the_installation_is_not_marked_error(): void
    {
        [$site, $installation] = $this->installation();
        $this->fakeCms([ControlPlaneAgentContract::THEME_UPDATE_PATH => [self::LOCKED, 409]]);

        $job = (new ThemeUpdateJob($installation->id))->withFakeQueueInteractions();
        $job->handle(app(ThemeRolloutService::class));

        $job->assertReleased(ControlPlaneAgentContract::THEME_SYNC_LOCK_RETRY_SECONDS);
        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Updating, $installation->status);
        $this->assertNull($installation->last_error);
        $this->assertSame('old-sha', $installation->pinned_sha);
        $this->assertSame('update', $site->auditLogs()->where('action', 'theme.sync_locked')->firstOrFail()->after['operation']);
        $this->assertFalse($site->auditLogs()->where('action', 'theme.update_failed')->exists());
    }

    public function test_update_job_fails_with_a_clear_message_after_the_last_retry(): void
    {
        [$site, $installation] = $this->installation();
        $this->fakeCms([ControlPlaneAgentContract::THEME_UPDATE_PATH => [self::LOCKED, 409]]);

        $job = (new ThemeUpdateJob($installation->id))->withFakeQueueInteractions();
        $job->job->attempts = ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES + 1;
        Cache::put('theme-sync-lock-retries:'.$job->uniqueId(), ControlPlaneAgentContract::THEME_SYNC_LOCK_MAX_RETRIES);
        $job->handle(app(ThemeRolloutService::class));

        $job->assertNotReleased();
        $job->assertNotFailed();
        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Error, $installation->status);
        $this->assertSame(__('agent.theme.sync_locked_exhausted', ['attempts' => 11, 'operation' => __('agent.theme.sync_lock_operations.update')]), $installation->last_error);
        $this->assertSame(
            'Sitede tema senkronu ya da temizlik sürdüğü için işlem yapılamadı (güncelleme, 11 deneme). Biraz sonra yeniden deneyin.',
            __('agent.theme.sync_locked_exhausted', ['attempts' => 11, 'operation' => __('agent.theme.sync_lock_operations.update', [], 'tr')], 'tr'),
        );
        $this->assertTrue($site->auditLogs()->where('action', 'theme.update_failed')->exists());
    }

    public function test_update_job_allows_ten_retries(): void
    {
        $job = new ThemeUpdateJob('x');

        $this->assertSame(11, $job->tries);
        $this->assertSame(1, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
        // Worst case: 11 runs × 120 s timeout + 10 × 60 s waits.
        $this->assertGreaterThan(11 * 120 + 10 * 60, $job->uniqueFor);
    }

    public function test_install_job_retries_when_install_activate_or_sync_is_locked(): void
    {
        $locked = '';
        $this->fakeCms([], $locked);

        foreach ([
            ControlPlaneAgentContract::THEME_INSTALL_PATH => 'install',
            ControlPlaneAgentContract::THEME_ACTIVATE_PATH => 'activate',
            ControlPlaneAgentContract::THEME_SYNC_PATH => 'sync',
        ] as $lockedPath => $operation) {
            [$site, $installation] = $this->installation(slug: 'kilit-'.$operation, status: ThemeInstallationStatus::Pending, active: false);
            $locked = $lockedPath;

            $job = (new ThemeInstallJob($installation->id, activate: true, sync: true))->withFakeQueueInteractions();
            $job->handle(app(ThemeRolloutService::class));

            $job->assertReleased(60);
            $installation->refresh();
            $this->assertNotSame(ThemeInstallationStatus::Error, $installation->status, $operation);
            $this->assertNull($installation->last_error, $operation);
            $this->assertSame($operation, $site->auditLogs()->where('action', 'theme.sync_locked')->firstOrFail()->after['operation']);
            $this->assertFalse($site->auditLogs()->whereIn('action', ['theme.install_failed', 'theme.sync_failed', 'theme.activate_failed'])->exists(), $operation);
        }
    }

    public function test_locked_data_install_during_sync_repair_is_a_lock_not_a_missing_package(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Pending, active: false);
        $this->fakeCms([
            ControlPlaneAgentContract::THEME_SYNC_PATH => [['ok' => false, 'error' => 'data_package_missing', 'message' => 'paket yok'], 422],
            ControlPlaneAgentContract::THEME_DATA_INSTALL_PATH => [self::LOCKED, 409],
        ]);

        $job = (new ThemeInstallJob($installation->id, activate: false, sync: true))->withFakeQueueInteractions();
        $job->handle(app(ThemeRolloutService::class));

        $job->assertReleased(60);
        $this->assertNull($installation->fresh()->last_error);
        $this->assertFalse($site->auditLogs()->where('action', 'theme.data_install_failed')->exists());
        $this->assertSame(1, $site->auditLogs()->where('action', 'theme.sync_locked')->count());
    }

    public function test_install_retry_resumes_after_the_steps_that_already_ran(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Pending, active: false);
        $installation->forceFill(['pinned_sha' => null])->save();
        $calls = ['install' => 0, 'activate' => 0, 'sync' => 0];
        $syncLocked = true;

        Http::fake(function (Request $request) use (&$calls, &$syncLocked) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                ControlPlaneAgentContract::THEME_INSTALL_PATH => (function () use (&$calls) {
                    $calls['install']++;

                    return Http::response(['ok' => true, 'theme_id' => 'wetsan', 'sha' => 'sha-run-'.$calls['install']], 200);
                })(),
                ControlPlaneAgentContract::THEME_ACTIVATE_PATH => (function () use (&$calls) {
                    $calls['activate']++;

                    return Http::response(['ok' => true, 'active_theme_id' => 'wetsan'], 200);
                })(),
                ControlPlaneAgentContract::THEME_SYNC_PATH => (function () use (&$calls, $syncLocked) {
                    $calls['sync']++;

                    return $syncLocked
                        ? Http::response(self::LOCKED, 409)
                        : Http::response(['ok' => true, 'queued' => true, 'task_id' => 't-2'], 200);
                })(),
                default => Http::response('ok', 200),
            };
        });

        $first = (new ThemeInstallJob($installation->id, activate: true, sync: true))->withFakeQueueInteractions();
        $first->handle(app(ThemeRolloutService::class));
        $first->assertReleased(60);

        // The installed SHA is on the row, not only in memory.
        $this->assertSame('sha-run-1', $installation->fresh()->pinned_sha);

        $syncLocked = false;
        $second = (new ThemeInstallJob($installation->id, activate: true, sync: true))->withFakeQueueInteractions();
        $second->job->attempts = 2;
        $second->handle(app(ThemeRolloutService::class));

        $second->assertNotReleased();
        $second->assertNotFailed();
        $this->assertSame(['install' => 1, 'activate' => 1, 'sync' => 2], $calls);
        $this->assertSame(1, $site->auditLogs()->where('action', 'theme.activated')->count());
        $installation->refresh();
        $this->assertSame('sha-run-1', $installation->pinned_sha);
        $this->assertSame(ThemeInstallationStatus::Active, $installation->status);
        $this->assertTrue($installation->is_active);
        $this->assertTrue($site->auditLogs()->where('action', 'theme.install_succeeded')->exists());
    }

    public function test_install_that_runs_out_at_the_sync_step_says_so(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Pending, active: false);
        $this->fakeCms([ControlPlaneAgentContract::THEME_SYNC_PATH => [self::LOCKED, 409]]);

        $job = (new ThemeInstallJob($installation->id, activate: true, sync: true))->withFakeQueueInteractions();
        $job->job->attempts = 11;
        Cache::put('theme-sync-lock-retries:'.$job->uniqueId(), 10);
        $job->handle(app(ThemeRolloutService::class));

        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Error, $installation->status);
        $this->assertSame(__('agent.theme.sync_locked_exhausted', ['attempts' => 11, 'operation' => __('agent.theme.sync_lock_operations.sync')]), $installation->last_error);
        $this->assertTrue($site->auditLogs()->where('action', 'theme.sync_failed')->exists());
        $this->assertFalse($site->auditLogs()->where('action', 'theme.install_failed')->exists());
    }

    public function test_a_failed_activation_inside_an_install_is_an_activate_error(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Pending, active: false);
        $this->fakeCms([ControlPlaneAgentContract::THEME_ACTIVATE_PATH => [['ok' => false, 'error' => 'server_error'], 500]]);

        $job = (new ThemeInstallJob($installation->id, activate: true, sync: false))->withFakeQueueInteractions();
        $job->handle(app(ThemeRolloutService::class));

        $job->assertNotReleased();
        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Error, $installation->status);
        $this->assertFalse($installation->is_active);
        $this->assertTrue($site->auditLogs()->where('action', 'theme.activate_failed')->exists());
        $this->assertFalse($site->auditLogs()->where('action', 'theme.install_succeeded')->exists());
    }

    public function test_assign_and_reinstall_are_refused_while_the_job_waits_on_the_lock(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Installing);
        Queue::fake();
        $held = Cache::lock(UniqueLock::getKey(new ThemeInstallJob($installation->id)), 2400);
        $this->assertTrue($held->get());

        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan'])
            ->assertRedirect()
            ->assertSessionHas('error', __('sites.theme_flash.job_busy'));

        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.reinstall', [$site, $installation]))
            ->assertSessionHas('error', __('sites.theme_flash.job_busy'));

        Queue::assertNothingPushed();
        $this->assertFalse($site->auditLogs()->whereIn('action', ['theme.assign_started', 'theme.reinstall_started'])->exists());
        $this->assertSame(ThemeInstallationStatus::Installing, $installation->fresh()->status);

        // A row left in `installing` with no job behind it does not block a new assign.
        $held->release();
        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan'])
            ->assertSessionHas('status');
        Queue::assertPushed(ThemeInstallJob::class);
    }

    public function test_a_delayed_sync_rollback_skips_a_newer_sync(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Error);
        $installation->forceFill(['last_sync_task_id' => '88'])->save();
        Http::fake();

        $job = (new ThemeRollbackJob($installation->id, 'sync', '/ → 500', taskId: '77'))->withFakeQueueInteractions();
        $job->handle(app(ThemeRolloutService::class));

        Http::assertNothingSent();
        $job->assertNotReleased();
        $this->assertSame('88', (string) $installation->fresh()->last_sync_task_id);
        $this->assertSame('77', $site->auditLogs()->where('action', 'theme.rollback_skipped_stale')->firstOrFail()->after['expected_task_id']);
    }

    public function test_update_sync_assign_and_reinstall_wait_for_a_pending_rollback(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Error);
        Queue::fake();
        Http::fake();
        $held = Cache::lock(UniqueLock::getKey(new ThemeRollbackJob($installation->id, 'files')), 2400);
        $this->assertTrue($held->get());
        $operator = $this->operator();

        foreach ([
            fn () => $this->post(route('ops.sites.themes.update', [$site, $installation])),
            fn () => $this->post(route('ops.sites.themes.sync', [$site, $installation])),
            fn () => $this->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan']),
            fn () => $this->post(route('ops.sites.themes.reinstall', [$site, $installation])),
        ] as $call) {
            $this->actingAs($operator)->from(route('ops.sites.show', $site));
            $call()->assertSessionHas('error', __('sites.theme_flash.rollback_pending'));
        }

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertFalse($site->auditLogs()->whereIn('action', ['theme.assign_started', 'theme.reinstall_started', 'theme.sync_failed'])->exists());
    }

    public function test_a_queued_update_job_blocks_assign_whatever_the_row_status(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Active);
        Queue::fake();
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new ThemeUpdateJob($installation->id)), 2400)->get());

        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan'])
            ->assertSessionHas('error', __('sites.theme_flash.job_busy'));

        Queue::assertNothingPushed();
    }

    public function test_a_dead_job_lock_on_a_stale_row_is_released(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Installing);
        Queue::fake();
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new ThemeInstallJob($installation->id)), 2400)->get());

        // Recently touched: a live job may still hold the lock.
        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan'])
            ->assertSessionHas('error', __('sites.theme_flash.job_busy'));

        SiteThemeInstallation::query()->whereKey($installation->id)->update(['updated_at' => now()->subHour()]);

        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.assign', $site), ['theme_id' => 'wetsan'])
            ->assertSessionHas('status');

        Queue::assertPushed(ThemeInstallJob::class);
        $audit = $site->auditLogs()->where('action', 'theme.job_lock_released_stale')->firstOrFail();
        $this->assertSame(['ThemeInstallJob'], $audit->after['jobs']);
    }

    public function test_failed_install_job_drops_its_progress(): void
    {
        [, $installation] = $this->installation(status: ThemeInstallationStatus::Installing);
        Cache::put('theme-install-progress:'.$installation->id, ['install', 'activate'], 2400);

        (new ThemeInstallJob($installation->id))->failed(null);

        $this->assertFalse(Cache::has('theme-install-progress:'.$installation->id));
        $this->assertSame(ThemeInstallationStatus::Error, $installation->fresh()->status);
    }

    public function test_a_retry_the_lock_did_not_cause_fails_the_job(): void
    {
        [, $installation] = $this->installation();
        Http::fake();

        $job = (new ThemeUpdateJob($installation->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;
        $job->handle(app(ThemeRolloutService::class));

        $job->assertFailed();
        Http::assertNothingSent();
    }

    public function test_sync_now_from_the_panel_shows_the_lock_and_keeps_the_row(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Active);
        $this->fakeCms([ControlPlaneAgentContract::THEME_SYNC_PATH => [self::LOCKED, 409]]);

        $this->actingAs($this->operator())
            ->from(route('ops.sites.show', $site))
            ->post(route('ops.sites.themes.sync', [$site, $installation]))
            ->assertRedirect()
            ->assertSessionHas('error', __('agent.theme.sync_locked'));

        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Active, $installation->status);
        $this->assertNull($installation->last_error);
        $this->assertTrue($site->auditLogs()->where('action', 'theme.sync_locked')->exists());
        $this->assertFalse($site->auditLogs()->where('action', 'theme.sync_failed')->exists());
    }

    public function test_mcp_sync_and_activate_return_an_actionable_message(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Active, active: false);
        $this->fakeCms([
            ControlPlaneAgentContract::THEME_SYNC_PATH => [self::LOCKED, 409],
            ControlPlaneAgentContract::THEME_ACTIVATE_PATH => [self::LOCKED, 409],
        ]);
        [, $plain] = McpToken::issue($this->operator(), 'agent', ['read', 'write']);

        foreach ([
            ['sync_theme_content', ['site' => $site->slug, 'theme_id' => 'wetsan']],
            ['activate_theme', ['site' => $site->slug, 'theme_id' => 'wetsan', 'confirmed' => true]],
        ] as [$tool, $arguments]) {
            $result = $this->tool($tool, $arguments, $plain);

            $this->assertTrue($result['isError'], $tool);
            $this->assertStringContainsString(__('agent.theme.sync_locked'), json_encode($result, JSON_UNESCAPED_UNICODE), $tool);
        }

        $installation->refresh();
        $this->assertSame(ThemeInstallationStatus::Active, $installation->status);
        $this->assertFalse($installation->is_active);
        $this->assertNull($installation->last_error);

        $activity = $this->tool('list_site_activity', ['site' => $site->slug], $plain)['structuredContent']['activity'];
        $this->assertContains('theme.sync_locked', array_column($activity, 'action'));
    }

    public function test_deferred_sync_after_deploy_keeps_its_flag_and_is_released(): void
    {
        [$site, $installation] = $this->installation(status: ThemeInstallationStatus::Active);
        $installation->forceFill(['pending_sync_after_deploy' => true])->save();
        $this->fakeCms([ControlPlaneAgentContract::THEME_SYNC_PATH => [self::LOCKED, 409]]);

        $job = (new ThemeSyncAfterDeployJob($site->id))->withFakeQueueInteractions();
        $job->handle(app(ThemeRolloutService::class));

        $job->assertReleased(60);
        $installation->refresh();
        $this->assertTrue($installation->pending_sync_after_deploy);
        $this->assertSame(ThemeInstallationStatus::Active, $installation->status);

        $last = (new ThemeSyncAfterDeployJob($site->id))->withFakeQueueInteractions();
        $last->job->attempts = 11;
        Cache::put('theme-sync-lock-retries:'.$last->uniqueId(), 10);
        $last->handle(app(ThemeRolloutService::class));

        $last->assertNotReleased();
        $installation->refresh();
        $this->assertFalse($installation->pending_sync_after_deploy);
        $this->assertSame(ThemeInstallationStatus::Error, $installation->status);
        $this->assertSame(__('agent.theme.sync_locked_exhausted', ['attempts' => 11, 'operation' => __('agent.theme.sync_lock_operations.sync')]), $installation->last_error);
        $this->assertTrue($site->auditLogs()->where('action', 'theme.sync_failed')->exists());
    }

    public function test_fleet_update_reports_a_locked_site_as_will_retry(): void
    {
        [$locked, $lockedRow] = $this->installation(slug: 'kilitli', status: ThemeInstallationStatus::Active);
        $free = Site::factory()->withSecrets()->create([
            'slug' => 'serbest',
            'status' => SiteStatus::Active,
            'primary_domain' => 'serbest.testdomain.tr',
            'agent_base_url' => 'https://serbest.testdomain.tr',
        ]);
        SiteThemeInstallation::factory()->create([
            'site_id' => $free->id,
            'theme_id' => $lockedRow->theme_id,
            'is_active' => true,
            'status' => ThemeInstallationStatus::Active,
            'pinned_sha' => 'old-sha',
        ]);

        Http::fake(function (Request $request) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);

            return $host === 'kilit.testdomain.tr'
                ? Http::response(self::LOCKED, 409)
                : Http::response(['ok' => true, 'theme_id' => 'wetsan', 'sha' => 'new-sha'], 200);
        });

        [, $plain] = McpToken::issue($this->operator(), 'agent', ['read', 'write']);
        $result = $this->tool('update_theme_fleet', ['theme_id' => 'wetsan', 'sites' => ['kilitli', 'serbest'], 'dry_run' => false], $plain);

        $this->assertFalse($result['isError'], json_encode($result));
        $rows = collect($result['structuredContent']['sites'])->keyBy('site');
        $this->assertSame('will_retry', $rows['kilitli']['status']);
        $this->assertTrue($rows['kilitli']['ok']);
        $this->assertSame(__('agent.theme.sync_locked_will_retry', ['seconds' => 60, 'retries' => 10]), $rows['kilitli']['message']);
        $this->assertStringContainsString('yeniden denenecek', __('agent.theme.sync_locked_will_retry', [], 'tr'));
        $this->assertSame('queued', $rows['serbest']['status']);

        $this->assertNotSame(ThemeInstallationStatus::Error, $lockedRow->fresh()->status);
        $this->assertNull($lockedRow->fresh()->last_error);
    }

    /**
     * @param  array<string, array{0: array<string, mixed>, 1: int}>  $overrides
     * @param  string|null  $lockedPath  by reference: the path answering 409 theme_sync_locked
     */
    private function fakeCms(array $overrides, ?string &$lockedPath = null): void
    {
        Http::fake(function (Request $request) use ($overrides, &$lockedPath) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($lockedPath !== null && $path === $lockedPath) {
                return Http::response(self::LOCKED, 409);
            }
            if (isset($overrides[$path])) {
                return Http::response($overrides[$path][0], $overrides[$path][1]);
            }

            return match ($path) {
                ControlPlaneAgentContract::THEME_INSTALL_PATH, ControlPlaneAgentContract::THEME_UPDATE_PATH => Http::response(['ok' => true, 'theme_id' => 'wetsan', 'sha' => 'new-sha'], 200),
                ControlPlaneAgentContract::THEME_ACTIVATE_PATH => Http::response(['ok' => true, 'active_theme_id' => 'wetsan'], 200),
                ControlPlaneAgentContract::THEME_SYNC_PATH => Http::response(['ok' => true, 'queued' => true, 'task_id' => 't-1'], 200),
                default => Http::response(['ok' => true], 200),
            };
        });
    }

    /**
     * @return array{0: Site, 1: SiteThemeInstallation}
     */
    private function installation(
        string $slug = 'kilit',
        ThemeInstallationStatus $status = ThemeInstallationStatus::Active,
        bool $active = true,
    ): array {
        $host = $slug === 'kilit' || $slug === 'kilitli' ? 'kilit.testdomain.tr' : $slug.'.testdomain.tr';
        $site = Site::factory()->withSecrets()->create([
            'slug' => $slug,
            'status' => SiteStatus::Active,
            'primary_domain' => $host,
            'agent_base_url' => 'https://'.$host,
            'last_health_at' => now(),
            'last_health_payload' => ['ok' => true, 'status' => 'healthy', 'deamon_version' => '1.2.99', 'active_theme_id' => 'default'],
        ]);
        $theme = Theme::query()->where('theme_id', 'wetsan')->first() ?? Theme::factory()->publicCatalog()->create([
            'theme_id' => 'wetsan',
            'repo_full_name' => 'deamon-themes/premium-wetsan',
            'latest_sha' => 'latest-sha',
        ]);
        $installation = SiteThemeInstallation::factory()->create([
            'site_id' => $site->id,
            'theme_id' => $theme->id,
            'is_active' => $active,
            'status' => $status,
            'last_error' => null,
            'pinned_sha' => 'old-sha',
        ]);

        return [$site, $installation];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structuredContent: array<string, mixed>}
     */
    private function tool(string $name, array $arguments, string $token): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result');
    }

    private function operator(): User
    {
        $operator = User::factory()->create();
        $operator->assignRole(OpsRole::Operator->value);

        return $operator;
    }
}
