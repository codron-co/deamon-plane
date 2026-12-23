<?php

namespace Tests\Feature\Push;

use App\Enums\SiteStatus;
use App\Models\PushDailyCount;
use App\Models\PushGatewaySetting;
use App\Models\PushRequest;
use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PushSendTest extends PushTestCase
{
    public function test_a_site_only_reaches_its_own_app(): void
    {
        $this->fakePush();
        $mine = $this->site();
        $this->register($mine);
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->register($other, ['ios_bundle_id' => 'tr.example.other']);

        // Whatever the body says about an app is ignored.
        $this->cms('send', $mine, $this->message(['bundle_id' => 'tr.example.other', 'app' => 'tr.example.other', 'notification' => ['topic' => 'tr.example.other']]))
            ->assertOk()->assertExactJson(['ok' => true, 'results' => [['i' => 0, 'status' => 'sent', 'reason' => '', 'gone_since' => null, 'retry_after' => null]]]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::APNS.self::token('a')
            && $request->header('apns-topic') === [self::BUNDLE]);
    }

    public function test_the_signature_decides_which_site_asks(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test', 'agent_secret_encrypted' => 'secret-of-the-other']);

        $this->assertRefused($this->cms('send', $site, $this->message(), 'wrong-secret'), 401, 'unauthorized');
        $this->assertRefused($this->cms('send', $site, $this->message(), 'secret-of-the-other'), 401, 'unauthorized');
        $this->assertRefused($this->cms('send', $other, $this->message()), 403, 'app_not_registered');
        Http::assertNothingSent();
        $this->assertSame(0, PushRequest::query()->count());
    }

    public function test_sites_that_are_not_running_are_refused(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);

        foreach ([SiteStatus::Stopped, SiteStatus::Draft, SiteStatus::Provisioning, SiteStatus::Archived] as $status) {
            DB::table('sites')->where('id', $site->id)->update(['status' => $status->value]);
            $this->assertRefused($this->cms('send', $site, $this->message()), 403, 'site_inactive');
            $this->assertRefused($this->cms('status', $site, ['purpose' => 'push.status']), 403, 'site_inactive');
        }
        DB::table('sites')->where('id', $site->id)->update(['status' => 'active', 'deleted_at' => now()]);
        $this->assertRefused($this->cms('send', $site, $this->message()), 403, 'site_inactive');
        // An archived site still has to sign correctly.
        $this->assertRefused($this->cms('send', $site, $this->message(), 'wrong-secret'), 401, 'unauthorized');
        Http::assertNothingSent();
    }

    public function test_switches_and_missing_keys(): void
    {
        $this->fakePush();
        $site = $this->site();
        $app = $this->register($site, ['push_enabled' => false]);
        $this->assertRefused($this->cms('send', $site, $this->message()), 403, 'push_disabled');

        $app->update(['push_enabled' => true]);
        PushGatewaySetting::query()->create(['id' => 1, 'paused_at' => now()]);
        $this->assertRefused($this->cms('send', $site, $this->message()), 403, 'push_disabled');
        $this->cms('status', $site, ['purpose' => 'push.status'])->assertOk()
            ->assertJsonPath('ready', ['ios' => ['production' => false, 'sandbox' => false], 'android' => ['production' => false]])
            ->assertJsonPath('problems', ['ios' => 'push_disabled', 'android' => 'push_disabled']);

        PushGatewaySetting::query()->update(['paused_at' => null]);
        $this->assertRefused($this->cms('send', $site, $this->message(['environment' => 'sandbox'])), 503, 'not_configured');
        $app->update(['ios_bundle_id' => null]);
        $this->assertRefused($this->cms('send', $site, $this->message()), 403, 'app_not_registered');
        Http::assertNothingSent();
        $this->assertSame(0, PushRequest::query()->count());

        // Nothing was bound to the id, so the same call works once the problem is gone.
        $app->update(['ios_bundle_id' => self::BUNDLE]);
        $this->cms('send', $site, $this->message())->assertOk()->assertJsonPath('results.0.status', 'sent');
    }

    public function test_a_key_that_cannot_be_read_is_not_configured(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        DB::table('push_credentials')->update(['secret' => 'written-with-another-app-key']);

        $this->assertRefused($this->cms('send', $site, $this->message()), 503, 'not_configured');
        $this->cms('status', $site, ['purpose' => 'push.status'])->assertOk()->assertJsonPath('problems', ['ios' => 'not_configured', 'android' => 'not_configured']);
        Http::assertNothingSent();
    }

    public function test_status_matches_the_contract(): void
    {
        $site = $this->site();
        $none = ['ok' => true, 'apps' => ['ios' => null, 'android' => null], 'ready' => ['ios' => ['production' => false, 'sandbox' => false], 'android' => ['production' => false]], 'problems' => ['ios' => 'not_configured', 'android' => 'not_configured']];
        $this->cms('status', $site, ['purpose' => 'push.status'])->assertOk()->assertExactJson($none);

        $this->register($site, ['android_package' => null]);
        $this->cms('status', $site, ['purpose' => 'push.status'])->assertOk()->assertExactJson([
            'ok' => true,
            'apps' => ['ios' => self::BUNDLE, 'android' => null],
            'ready' => ['ios' => ['production' => true, 'sandbox' => false], 'android' => ['production' => false]],
            'problems' => ['ios' => null, 'android' => 'not_configured'],
        ]);
        // A signed body of another endpoint is not good here.
        $this->assertRefused($this->cms('status', $site, $this->message()), 422, 'invalid');
        $this->assertRefused($this->cms('send', $site, ['purpose' => 'push.status']), 422, 'invalid');
    }

    public function test_a_repeated_call_gets_the_same_answer_without_sending(): void
    {
        $this->fakePush(Http::sequence()->push('', 200)->push(['reason' => 'Unregistered', 'timestamp' => 1_790_000_000_500], 410));
        $site = $this->site();
        $app = $this->register($site);
        $message = $this->message(['devices' => [self::token('a'), self::token('b')]]);

        $first = $this->cms('send', $site, $message)->assertOk()->json();
        $this->assertSame(['i' => 1, 'status' => 'gone', 'reason' => 'Unregistered', 'gone_since' => 1_790_000_000, 'retry_after' => null], $first['results'][1]);

        // Also when sending was switched off in between: only the answer was lost.
        $app->update(['push_enabled' => false]);
        $this->travel(23)->hours();
        $this->cms('send', $site, $message)->assertOk()->assertExactJson($first);
        Http::assertSentCount(2);
        $this->assertSame(2, (int) PushDailyCount::query()->sum('total'));

        $this->assertRefused($this->cms('send', $site, $this->message(['devices' => [self::token('c')]])), 422, 'request_mismatch');
        $this->assertRefused($this->cms('send', $site, array_replace_recursive($message, ['notification' => ['title' => 'Başka']])), 422, 'request_mismatch');
        Http::assertSentCount(2);
    }

    public function test_the_same_id_of_two_sites_does_not_mix(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->register($other, ['ios_bundle_id' => 'tr.example.other']);

        $this->cms('send', $site, $this->message())->assertOk();
        $this->cms('send', $other, $this->message(['devices' => [self::token('b')]]))->assertOk();
        Http::assertSentCount(2);
    }

    public function test_a_running_call_is_locked_and_a_dead_one_is_never_sent_again(): void
    {
        $site = $this->site();
        $this->register($site);
        $message = $this->message(['devices' => [self::token('a'), self::token('b')]]);
        $answers = [];
        $this->fakePush(function () use (&$answers, $site, $message) {
            // The CMS gave up waiting and asks again while the first call is still sending.
            if ($answers === []) {
                $answers[] = $this->cms('send', $site, $message);
            }

            return Http::response('', 200);
        });
        $this->cms('send', $site, $message)->assertOk();
        $this->assertRefused($answers[0], 409, 'in_progress');
        Http::assertSentCount(2);

        // The process died: a row without results.
        PushRequest::query()->update(['results' => null, 'running_until' => now()->addSeconds(30)]);
        PushDailyCount::query()->delete();
        $this->assertRefused($this->cms('send', $site, $message), 409, 'in_progress');
        $this->travel(31)->seconds();
        $rows = $this->cms('send', $site, $message)->assertOk()->json('results');
        $this->assertSame([['i' => 0, 'status' => 'failed', 'reason' => 'Interrupted', 'gone_since' => null, 'retry_after' => null], ['i' => 1, 'status' => 'failed', 'reason' => 'Interrupted', 'gone_since' => null, 'retry_after' => null]], $rows);
        $this->assertSame($rows, $this->cms('send', $site, $message)->assertOk()->json('results'));
        Http::assertSentCount(2);
        $this->assertSame(2, (int) PushDailyCount::query()->where('reason', 'Interrupted')->sum('total'));
    }

    public function test_neither_devices_nor_text_nor_keys_are_kept(): void
    {
        Log::spy();
        $this->fakePush(Http::failedConnection('could not reach /3/device/'.self::token('a')));
        $site = $this->site();
        $this->register($site);

        $answer = $this->cms('send', $site, $this->message())->assertOk()->assertJsonPath('results.0.status', 'retry')->assertJsonPath('results.0.reason', 'ConnectionFailed')->assertJsonPath('results.0.retry_after', 1);
        $stored = json_encode([DB::table('push_requests')->get(), DB::table('push_daily_counts')->get(), DB::table('audit_logs')->get()]).$answer->getContent();
        foreach ([self::token('a'), 'Mezat', 'katılın', '/urunler'] as $private) {
            $this->assertStringNotContainsString($private, $stored);
        }
        $this->assertNoKey($stored);
        $this->assertNoKey((string) json_encode(DB::table('push_credentials')->get()));
        foreach (['error', 'warning', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_bad_bodies_are_refused_before_anything_is_sent(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $note = fn (array $change): array => $this->message(['notification' => $change]);
        $bad = [
            'not json', '[]',
            $this->message(['request_id' => 'x']), $this->message(['platform' => 'web']), $this->message(['environment' => 'staging']),
            $this->message(['platform' => 'android', 'environment' => 'sandbox']),
            $note(['id' => 'abc']), $note(['id' => '0']), $note(['title' => '']), $note(['body' => 5]), $note(['expires_at' => 'soon']),
            $note(['collapse_id' => str_repeat('x', 65)]), $note(['collapse_id' => "n-1\r\nx: y"]), $note(['body' => str_repeat('a', 4096)]),
            ['devices' => []] + $this->message(), ['devices' => 'x'] + $this->message(), ['devices' => [5]] + $this->message(),
            ['devices' => array_map(static fn (int $i): string => str_pad(dechex($i), 64, '0', STR_PAD_LEFT), range(1, 101))] + $this->message(),
        ];
        foreach ($bad as $body) {
            $this->assertRefused($this->cms('send', $site, $body), 422, 'invalid');
        }
        $this->assertRefused($this->cms('send', $site, str_repeat(' ', 256 * 1024 + 1)), 422, 'invalid');
        Http::assertNothingSent();
    }

    public function test_a_strange_token_never_becomes_a_part_of_the_address(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);

        $rows = $this->cms('send', $site, $this->message(['devices' => ['../../evil?x=', self::token('b'), self::token('b')]]))->assertOk()->json('results');
        $this->assertSame([['failed', 'InvalidToken'], ['sent', ''], ['sent', '']], array_map(static fn (array $row): array => [$row['status'], $row['reason']], $rows));
        $this->assertSame([0, 1, 2], array_column($rows, 'i'));
        Http::assertSentCount(1);
    }

    public function test_a_message_that_is_too_late_is_not_sent(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $this->cms('send', $site, $this->message(['notification' => ['expires_at' => now()->subMinute()->getTimestamp()]]))
            ->assertOk()->assertJsonPath('results.0.status', 'failed')->assertJsonPath('results.0.reason', 'Expired');
        Http::assertNothingSent();
    }

    public function test_a_site_has_a_rate_limit_and_few_sends_run_at_once(): void
    {
        config(['ops.push.concurrent_sends' => 1, 'ops.push.site_per_minute' => 3]);
        $this->fakePush();
        $site = $this->site();
        $this->register($site);

        $lock = Cache::lock('push:slot:0', 60);
        $lock->get();
        $this->cms('send', $site, $this->message())->assertStatus(429)->assertExactJson(['ok' => false, 'error' => 'rate_limited', 'retry_after' => 5]);
        $this->assertSame(0, PushRequest::query()->count());
        $lock->release();

        $this->cms('send', $site, $this->message())->assertOk();
        // The slot is free again after a call.
        $this->cms('send', $site, $this->message(['request_id' => '1f8fad5b-d9cb-469f-a165-70867728950e']))->assertOk();
        $limited = $this->cms('send', $site, $this->message());
        $this->assertRefused($limited, 429, 'rate_limited');
        $this->assertIsInt($limited->json('retry_after'));
        $this->assertGreaterThan(0, $limited->json('retry_after'));
    }

    public function test_one_site_cannot_take_every_slot(): void
    {
        $a = $this->site();
        $this->register($a);
        $b = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->register($b, ['ios_bundle_id' => 'tr.example.other']);
        $call = fn (Site $site, int $number) => $this->cms('send', $site, $this->message(['request_id' => $number.'f8fad5b-d9cb-469f-a165-70867728950e', 'devices' => [self::token((string) $number)]]));
        $answers = [];
        // Every call starts the next one while it is still waiting for Apple.
        $this->fakePush(function (Request $request) use (&$answers, $call, $a, $b) {
            $number = (int) substr($request->url(), -1);
            if ($number === 1) {
                $answers['a2'] = $call($a, 2);
            } elseif ($number === 2) {
                $answers['a3'] = $call($a, 3);
                $answers['b'] = $call($b, 4);
            }

            return Http::response('', 200);
        });

        $call($a, 1)->assertOk();
        $answers['a2']->assertOk();
        $this->assertRefused($answers['a3'], 429, 'rate_limited');
        $answers['b']->assertOk()->assertJsonPath('results.0.status', 'sent');
        // All slots are free again.
        $call($a, 3)->assertOk();
    }

    public function test_the_total_limit_stays_and_a_refused_call_gives_its_own_slot_back(): void
    {
        config(['ops.push.concurrent_sends' => 1]);
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $lock = Cache::lock('push:slot:0', 60);
        $lock->get();
        for ($i = 0; $i < 3; $i++) {
            $this->assertRefused($this->cms('send', $site, $this->message()), 429, 'rate_limited');
        }
        $lock->release();
        $this->cms('send', $site, $this->message())->assertOk();
    }

    public function test_forged_requests_do_not_stop_the_sites_behind_the_same_address(): void
    {
        config(['ops.push.forged_per_minute' => 3]);
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);

        // Good requests are not counted.
        $this->cms('status', $site, ['purpose' => 'push.status'])->assertOk();
        // A new site id in the header gives no new allowance.
        foreach ([$site->id, $other->id, (string) Str::ulid()] as $id) {
            $this->postJson('/internal/site/v1/push/send', [], ['X-Deamon-Site' => $id])->assertStatus(401);
        }
        $limited = $this->postJson('/internal/site/v1/push/send', [], ['X-Deamon-Site' => (string) Str::ulid()]);
        $this->assertRefused($limited, 429, 'rate_limited');
        $this->assertGreaterThan(0, $limited->json('retry_after'));
        $this->assertRefused($this->cms('send', $site, $this->message(), 'wrong-secret'), 429, 'rate_limited');

        $this->cms('send', $site, $this->message())->assertOk()->assertJsonPath('results.0.status', 'sent');
        Http::assertSentCount(1);
    }

    public function test_a_migration_that_stopped_halfway_runs_again(): void
    {
        $migration = require database_path('migrations/2026_12_23_300000_create_push_gateway_tables.php');
        $shape = fn (): array => collect(['push_credentials', 'site_mobile_apps', 'push_gateway_settings', 'push_requests', 'push_daily_counts'])
            ->mapWithKeys(fn (string $table): array => [$table => [
                collect(Schema::getIndexes($table))->map(fn (array $index): array => [$index['name'], $index['columns'], $index['unique']])->sort()->values()->all(),
                collect(Schema::getForeignKeys($table))->map(fn (array $key): array => [$key['columns'], $key['foreign_table'], $key['on_delete']])->sort()->values()->all(),
            ]])->all();
        $whole = $shape();
        $this->assertCount(4, $whole['site_mobile_apps'][1]);
        $site = $this->site();
        $this->register($site);

        // Stopped after the table and before its keys; the later tables are missing.
        Schema::drop('push_daily_counts');
        Schema::drop('push_requests');
        Schema::table('site_mobile_apps', function (Blueprint $table): void {
            $table->dropForeign(['fcm_credential_id']);
            $table->dropUnique('site_mobile_apps_site_id_unique');
        });
        $this->assertFalse(Schema::hasIndex('site_mobile_apps', 'site_mobile_apps_site_id_unique'));

        $migration->up();
        $migration->up();
        $this->assertEquals($whole, $shape());
        $this->assertSame(self::BUNDLE, DB::table('site_mobile_apps')->value('ios_bundle_id'));
    }

    public function test_old_answers_and_counts_are_pruned(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $this->cms('send', $site, $this->message())->assertOk();

        $this->travel(25)->hours();
        // The id is free again even before the nightly clean-up.
        $this->cms('send', $site, $this->message())->assertOk();
        Http::assertSentCount(2);
        $this->travel(91)->days();
        $this->artisan('model:prune', ['--model' => [PushRequest::class, PushDailyCount::class]])->assertSuccessful();
        $this->assertSame([0, 0], [PushRequest::query()->count(), PushDailyCount::query()->count()]);
    }
}
