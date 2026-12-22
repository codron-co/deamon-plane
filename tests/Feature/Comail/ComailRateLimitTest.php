<?php

namespace Tests\Feature\Comail;

use App\Enums\OpsRole;
use App\Jobs\ApplyComailPackageJob;
use App\Jobs\CollectComailRateLimitHitsJob;
use App\Jobs\SendOpsNotificationJob;
use App\Models\ComailRateLimitEvent;
use App\Models\MailPackage;
use App\Models\OpsNotification;
use App\Models\PlatformMailSetting;
use App\Services\Comail\ComailDomainProvisioner;
use App\Services\Comail\ComailRateLimitLog;
use App\Services\Mail\PlatformNotificationCatalog;
use App\Services\Mail\PlatformOpsMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\TestCase;

class ComailRateLimitTest extends TestCase
{
    use ComailTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpComail();
    }

    // ── Migration ───────────────────────────────────────────────────────

    public function test_migration_splits_the_default_and_keeps_chosen_values(): void
    {
        $this->assertSame(
            ['business' => 40, 'free' => 10, 'starter' => 20],
            MailPackage::query()->orderBy('slug')->pluck('rate_limit_per_hour', 'slug')->all(),
        );

        $migration = require database_path('migrations/2026_12_22_100000_add_comail_send_limits.php');
        $migration->down();
        MailPackage::query()->update(['rate_limit_per_hour' => 300]);
        MailPackage::query()->where('slug', 'business')->update(['rate_limit_per_hour' => 150]);
        $this->package('buyuk', 'Kurumsal', 300);
        $this->package('enterprise', 'Büyük', 300);
        $this->package('ajans', 'Ajans', 300);
        $migration->up();

        $this->assertSame(
            ['ajans' => 300, 'business' => 150, 'buyuk' => 60, 'enterprise' => 60, 'free' => 10, 'starter' => 20],
            MailPackage::query()->orderBy('slug')->pluck('rate_limit_per_hour', 'slug')->all(),
        );
        $this->assertSame([], $this->mailcow->paths('POST'));
    }

    // ── Switch off ──────────────────────────────────────────────────────

    public function test_switch_off_never_writes_an_existing_domain(): void
    {
        $site = $this->comailSite();
        $row = $this->comailDomain($site, 'acme.test', ['rate_limit_override' => 5]);
        $this->mailcow->rateLimits['acme.test'] = ['value' => '300', 'frame' => 'h'];

        ApplyComailPackageJob::dispatchSync((string) $site->id);
        app(ComailDomainProvisioner::class)->ensure($site, 'acme.test', true);
        $this->actingAs($this->opsUser())
            ->put(route('ops.sites.comail.rate-limit', [$site, $row]), ['rate_limit_override' => 7])
            ->assertSessionHasNoErrors();
        $this->artisan('ops:comail-rate-limits', ['--apply' => true])->assertFailed();
        $this->artisan('ops:comail-rate-limits')->assertSuccessful();
        (new CollectComailRateLimitHitsJob)->handle(app(ComailRateLimitLog::class));

        $this->assertSame(['value' => '300', 'frame' => 'h'], $this->mailcow->rateLimits['acme.test']);
        $this->assertNotContains('/edit/rl-domain', $this->mailcow->paths());
        $this->assertSame(7, $row->fresh()->rate_limit_override);
    }

    public function test_new_domain_gets_the_package_limit_with_the_switch_off(): void
    {
        $site = $this->comailSite();
        $row = app(ComailDomainProvisioner::class)->ensure($site, 'acme.test', true);

        $this->assertSame(['value' => '10', 'frame' => 'h'], $this->mailcow->rateLimits['acme.test']);
        $this->assertSame(10, $row->fresh()->rate_limit_applied);
    }

    // ── Switch on ───────────────────────────────────────────────────────

    public function test_package_change_reaches_mailcow_and_the_override_wins(): void
    {
        $this->enforce();
        $site = $this->comailSite();
        $this->comailDomain($site);
        $this->comailDomain($site, 'own.test', ['is_primary' => false, 'rate_limit_override' => 75]);
        $this->mailcow->rateLimits['acme.test'] = ['value' => '300', 'frame' => 'h'];
        // Hand-set, but the override is the operator's word.
        $this->mailcow->rateLimits['own.test'] = ['value' => '1000', 'frame' => 'h'];

        ApplyComailPackageJob::dispatchSync((string) $site->id);
        $this->assertSame('10', $this->mailcow->rateLimits['acme.test']['value']);
        $this->assertSame('75', $this->mailcow->rateLimits['own.test']['value']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'comail.rate_limit_applied', 'subject_id' => $site->id]);

        // Plane's own earlier value is not mistaken for a hand-set one.
        MailPackage::default()->forceFill(['rate_limit_per_hour' => 15])->save();
        ApplyComailPackageJob::dispatchSync((string) $site->id);
        $this->assertSame('15', $this->mailcow->rateLimits['acme.test']['value']);
        $this->assertSame('75', $this->mailcow->rateLimits['own.test']['value']);
    }

    public function test_hand_set_limit_is_left_alone(): void
    {
        $this->enforce();
        $site = $this->comailSite();
        $row = $this->comailDomain($site);
        $this->mailcow->rateLimits['acme.test'] = ['value' => '1000', 'frame' => 'h'];

        ApplyComailPackageJob::dispatchSync((string) $site->id);
        $this->assertSame('1000', $this->mailcow->rateLimits['acme.test']['value']);

        // The same number per minute is a different, hand-set limit too.
        $this->mailcow->rateLimits['acme.test'] = ['value' => '10', 'frame' => 'm'];
        ApplyComailPackageJob::dispatchSync((string) $site->id);
        $this->assertSame('m', $this->mailcow->rateLimits['acme.test']['frame']);
        $this->assertNull($row->fresh()->rate_limit_applied);
        $this->assertNotContains('/edit/rl-domain', $this->mailcow->paths('POST'));
    }

    // ── Command ─────────────────────────────────────────────────────────

    public function test_command_is_a_dry_run_unless_told_to_apply(): void
    {
        $this->enforce();
        $site = $this->comailSite();
        $this->comailDomain($site);
        $other = $this->comailSite('hand.test');
        $this->comailDomain($other, 'hand.test');
        $this->mailcow->rateLimits = [
            'acme.test' => ['value' => '300', 'frame' => 'h'],
            'hand.test' => ['value' => '1000', 'frame' => 'h'],
            'stranger.test' => ['value' => '300', 'frame' => 'h'],
        ];
        $before = $this->mailcow->rateLimits;

        $this->assertSame(0, Artisan::call('ops:comail-rate-limits'));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('~acme\.test\s*\|\s*Ücretsiz\s*\|\s*300/saat\s*\|\s*10/saat\s*\|\s*değişecek~u', $output);
        $this->assertMatchesRegularExpression('~hand\.test\s*\|\s*Ücretsiz\s*\|\s*1000/saat\s*\|\s*-\s*\|\s*elle ayarlı~u', $output);
        $this->assertStringNotContainsString('stranger.test', $output);
        $this->assertSame($before, $this->mailcow->rateLimits);

        $this->artisan('ops:comail-rate-limits', ['--apply' => true])->assertSuccessful();
        $this->assertSame('10', $this->mailcow->rateLimits['acme.test']['value']);
        $this->assertSame('1000', $this->mailcow->rateLimits['hand.test']['value']);
        $this->assertSame('300', $this->mailcow->rateLimits['stranger.test']['value']);
    }

    public function test_dry_run_notes_equal_values_so_a_later_package_change_applies(): void
    {
        $site = $this->comailSite();
        $row = $this->comailDomain($site);
        $this->mailcow->rateLimits['acme.test'] = ['value' => '10', 'frame' => 'h'];

        // Works with the switch off and writes only Plane's own row.
        $this->artisan('ops:comail-rate-limits')->assertSuccessful();
        $this->assertSame(10, $row->fresh()->rate_limit_applied);
        $this->assertNotContains('/edit/rl-domain', $this->mailcow->paths());

        $this->enforce();
        MailPackage::default()->forceFill(['rate_limit_per_hour' => 12])->save();
        ApplyComailPackageJob::dispatchSync((string) $site->id);
        $this->assertSame('12', $this->mailcow->rateLimits['acme.test']['value']);
    }

    public function test_command_can_be_limited_to_one_domain(): void
    {
        $this->enforce();
        $site = $this->comailSite();
        $this->comailDomain($site);
        $this->comailDomain($site, 'second.test', ['is_primary' => false]);
        $this->mailcow->rateLimits = [
            'acme.test' => ['value' => '300', 'frame' => 'h'],
            'second.test' => ['value' => '300', 'frame' => 'h'],
        ];

        $this->artisan('ops:comail-rate-limits', ['--apply' => true, '--domain' => 'Second.test'])->assertSuccessful();
        $this->assertSame('300', $this->mailcow->rateLimits['acme.test']['value']);
        $this->assertSame('10', $this->mailcow->rateLimits['second.test']['value']);

        // An unknown or empty name never falls back to every domain.
        $this->artisan('ops:comail-rate-limits', ['--apply' => true, '--domain' => 'stranger.test'])->assertFailed();
        $this->artisan('ops:comail-rate-limits', ['--apply' => true, '--domain' => ''])->assertFailed();
        $this->assertSame('300', $this->mailcow->rateLimits['acme.test']['value']);
    }

    // ── Forms ───────────────────────────────────────────────────────────

    public function test_override_form_validates_audits_and_can_be_cleared(): void
    {
        Queue::fake([ApplyComailPackageJob::class]);
        $this->enforce();
        $site = $this->comailSite();
        $row = $this->comailDomain($site);
        $url = route('ops.sites.comail.rate-limit', [$site, $row]);
        $admin = $this->opsUser();

        $this->actingAs($admin)->get(route('ops.sites.show', $site))->assertOk()->assertSee('data-comail-rate-limit="10"', false);

        foreach (['0', '-1', '1.5', 'sınırsız', (string) (MailPackage::RATE_LIMIT_MAX + 1)] as $bad) {
            $this->actingAs($admin)->put($url, ['rate_limit_override' => $bad])->assertSessionHasErrors('rate_limit_override');
        }
        $this->assertNull($row->fresh()->rate_limit_override);
        Queue::assertNothingPushed();

        $this->actingAs($admin)->put($url, ['rate_limit_override' => '25'])->assertSessionHasNoErrors();
        $this->assertSame(25, $row->fresh()->rate_limit_override);
        Queue::assertPushed(ApplyComailPackageJob::class, 1);
        $this->assertSame(1, $site->auditLogs()->where('action', 'comail.rate_limit_changed')->count());

        $this->actingAs($admin)->put($url, ['rate_limit_override' => ''])->assertSessionHasNoErrors();
        $this->assertNull($row->fresh()->rate_limit_override);

        $this->actingAs($this->opsUser(OpsRole::Viewer))->put($url, ['rate_limit_override' => '25'])->assertForbidden();
        $foreign = $this->comailSite('other.test');
        $this->actingAs($admin)->put(route('ops.sites.comail.rate-limit', [$foreign, $row]), ['rate_limit_override' => '25'])->assertNotFound();
        $this->assertNull($row->fresh()->rate_limit_override);
    }

    public function test_package_form_saves_the_limit(): void
    {
        $admin = $this->opsUser();
        $package = MailPackage::default();
        $fields = [
            'name' => 'Ücretsiz', 'slug' => 'free', 'mailbox_limit' => 1, 'storage_mb' => 1024,
            'mailbox_max_quota_mb' => 1024, 'alias_limit' => 5, 'currency' => 'TRY', 'is_default' => '1', 'is_active' => '1',
        ];

        $this->actingAs($admin)->get(route('ops.mail-packages.edit', $package))->assertOk()->assertSee('name="rate_limit_per_hour" value="10"', false);
        foreach (['0', '', 'x'] as $bad) {
            $this->actingAs($admin)->put(route('ops.mail-packages.update', $package), $fields + ['rate_limit_per_hour' => $bad])
                ->assertSessionHasErrors('rate_limit_per_hour');
        }
        $this->actingAs($admin)->put(route('ops.mail-packages.update', $package), $fields + ['rate_limit_per_hour' => '12'])->assertSessionHasNoErrors();
        $this->assertSame(12, $package->fresh()->rate_limit_per_hour);

        // Left out (an older API client): the value stays.
        $this->actingAs($admin)->put(route('ops.mail-packages.update', $package), $fields)->assertSessionHasNoErrors();
        $this->assertSame(12, $package->fresh()->rate_limit_per_hour);

        $this->actingAs($admin)->post(route('ops.mail-packages.store'), ['name' => 'Yeni', 'slug' => 'yeni'] + $fields)
            ->assertSessionHasErrors('rate_limit_per_hour');
    }

    // ── Detection ───────────────────────────────────────────────────────

    public function test_log_entries_are_counted_once_without_any_content(): void
    {
        $site = $this->comailSite();
        $this->comailDomain($site);
        $this->mailcow->rateLimitLog = [
            $this->logEntry('B2', 'info@acme.test', now()->subMinutes(5)->getTimestamp()),
            $this->logEntry('B1', 'info@acme.test', now()->subDays(3)->getTimestamp()),
            // Sent with a foreign envelope domain by a mailbox of the customer.
            ['user' => 'info@acme.test'] + $this->logEntry('B0', 'x@foreign.test', now()->subDays(3)->getTimestamp()),
            $this->logEntry('A9', 'a@stranger.test', now()->subHour()->getTimestamp()),
            $this->logEntry('A8', 'info@acme.test', now()->subDays(120)->getTimestamp()),
            $this->logEntry('A7', 'not-an-address', now()->getTimestamp()),
        ];

        $this->collect();
        $this->collect();
        array_unshift($this->mailcow->rateLimitLog, $this->logEntry('B3', 'info@acme.test', now()->getTimestamp()));
        $this->collect();

        $this->assertSame(['acme.test' => 4, 'stranger.test' => 1], ComailRateLimitEvent::query()
            ->selectRaw('domain, count(*) as hits')->groupBy('domain')->orderBy('domain')->pluck('hits', 'domain')->map(fn ($hits) => (int) $hits)->all());

        $stored = json_encode(DB::table('comail_rate_limit_events')->get());
        foreach (['victim@', 'Gizli kampanya', 'info@', '203.0.113.9', 'msg-B2'] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }

        $this->actingAs($this->opsUser(OpsRole::Viewer))->get(route('ops.mail-packages.limit-hits'))
            ->assertOk()
            ->assertSeeInOrder(['data-limit-hit="acme.test"', $site->name, 'Ücretsiz', '<td data-hits-day>2</td>', '<td data-hits-week>4</td>'], false)
            ->assertSee('data-limit-hit="stranger.test"', false);
    }

    public function test_an_empty_or_failing_log_changes_nothing(): void
    {
        $this->collect();
        $this->mailcow->failOn['/get/logs/ratelimited/1000'] = 'access_denied';
        $this->collect();

        $this->assertDatabaseCount('comail_rate_limit_events', 0);
        $this->actingAs($this->opsUser())->get(route('ops.mail-packages.limit-hits'))->assertOk()->assertSee('data-comail-limit-hits-empty', false);
    }

    public function test_operators_are_told_once_a_day_and_the_customer_never(): void
    {
        Queue::fake([SendOpsNotificationJob::class]);
        $operator = $this->opsUser();
        $this->platformMail();
        $site = $this->comailSite('acme.test', ['platform_mail_recipient' => 'customer@acme.test']);
        $this->comailDomain($site);

        $this->mailcow->rateLimitLog = [
            $this->logEntry('B1', 'info@acme.test', now()->getTimestamp()),
            $this->logEntry('A1', 'a@stranger.test', now()->getTimestamp()),
        ];
        $this->collect();
        $this->travel(2)->hours();
        array_unshift($this->mailcow->rateLimitLog, $this->logEntry('B2', 'info@acme.test', now()->getTimestamp()));
        $this->collect();

        $sent = OpsNotification::query()->where('notification_key', PlatformNotificationCatalog::COMAIL_RATE_LIMITED)->get();
        $this->assertEqualsCanonicalizing(['ops@codron.test', $operator->email], $sent->pluck('recipient')->all());
        foreach (['victim@', 'Gizli kampanya', 'info@acme.test'] as $private) {
            $this->assertStringNotContainsString($private, $sent->first()->subject.$sent->first()->body);
        }

        $this->travel(23)->hours();
        array_unshift($this->mailcow->rateLimitLog, $this->logEntry('B3', 'info@acme.test', now()->getTimestamp()));
        $this->collect();
        $this->assertSame(4, OpsNotification::query()->count());

        // The mail itself can be built for a Plane user (unsubscribe link).
        Mail::fake();
        app(PlatformOpsMailer::class)->deliver($sent->firstWhere('user_id', $operator->id));
        Mail::assertSentCount(1);
    }

    public function test_an_alert_that_could_not_be_queued_is_tried_again(): void
    {
        $site = $this->comailSite();
        $row = $this->comailDomain($site);
        $this->mailcow->rateLimitLog = [$this->logEntry('B1', 'info@acme.test', now()->getTimestamp())];

        // Platform mail is not set up.
        $this->collect();

        $this->assertNull($row->fresh()->rate_limit_notified_at);
        $this->assertDatabaseCount('comail_rate_limit_events', 1);
    }

    private function enforce(): void
    {
        config(['ops.comail.rate_limits_enforced' => true]);
    }

    private function collect(): void
    {
        CollectComailRateLimitHitsJob::dispatchSync();
    }

    private function package(string $slug, string $name, int $limit): void
    {
        MailPackage::query()->create([
            'slug' => $slug, 'name' => $name, 'mailbox_limit' => 1, 'storage_mb' => 1024, 'mailbox_max_quota_mb' => 1024,
            'alias_limit' => 1, 'domain_limit' => 1, 'currency' => 'TRY', 'is_active' => true, 'rate_limit_per_hour' => $limit,
        ]);
    }

    private function platformMail(): void
    {
        PlatformMailSetting::query()->updateOrCreate([], [
            'enabled' => true, 'host' => 'smtp.example.test', 'port' => 587, 'username' => 'u', 'password' => 'p',
            'from_address' => 'plane@codron.test', 'default_admin_recipient' => 'ops@codron.test',
        ]);
    }

    /**
     * A row as mailcow's pipe_rl.php writes it.
     *
     * @return array<string, mixed>
     */
    private function logEntry(string $qid, string $from, int $time): array
    {
        return [
            'time' => $time, 'rcpt' => 'victim@example.test', 'from' => $from, 'user' => $from,
            'rl_info' => 'mailcow(RLabc)', 'rl_name' => 'mailcow', 'rl_hash' => 'RLabc', 'qid' => $qid, 'ip' => '203.0.113.9',
            'message_id' => 'msg-'.$qid.'@acme.test', 'header_subject' => 'Gizli kampanya', 'header_from' => 'Ali <'.$from.'>',
        ];
    }
}
