<?php

namespace Tests\Feature\SiteAssistant;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\SiteAssistantRun;
use App\Models\SiteAssistantSetting;
use App\Models\User;
use App\Services\SiteAssistant\Worker\AssistantLedger;
use App\Services\SiteAssistant\Worker\AssistantModels;
use App\Services\SiteAssistant\Worker\AssistantPause;
use App\Services\SiteAssistant\Worker\SampleRequests;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/** The settings of the worker and the measuring command. */
class WorkerPanelTest extends WorkerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_everything_starts_off_with_the_agreed_limits(): void
    {
        SiteAssistantSetting::query()->delete();
        $this->assertFalse(SiteAssistantSetting::current()->worker_enabled);
        \DB::table('site_assistant_settings')->insert(['id' => 1]);
        $row = SiteAssistantSetting::current();
        $this->assertSame([false, AssistantModels::DEFAULT, 50_000_000, 5_000_000, 1_000_000], [$row->worker_enabled, $row->modelId(), $row->monthlyCapMicros(), $row->siteCapMicros(), $row->requestCapMicros()]);
    }

    public function test_only_a_super_admin_sees_and_changes_the_worker(): void
    {
        $this->actingAs($this->user(OpsRole::Operator));
        $this->get(route('ops.settings'))->assertOk()->assertDontSee('data-assistant-worker', false);
        $this->put(route('ops.site-assistant.worker'), ['enabled' => 0])->assertForbidden();
        $this->put(route('ops.site-assistant.settings'), $this->form())->assertForbidden();
        $this->assertTrue(SiteAssistantSetting::current()->worker_enabled);
    }

    public function test_the_worker_is_switched_and_audited(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        AssistantPause::all('overloaded', 600);
        $this->get(route('ops.settings'))->assertOk()->assertSee('data-assistant-worker="paused"', false);
        $this->put(route('ops.site-assistant.worker'), ['enabled' => 0])->assertSessionHas('status');
        $this->assertFalse(SiteAssistantSetting::current()->worker_enabled);
        $this->get(route('ops.settings'))->assertSee('data-assistant-worker="off"', false);
        $this->put(route('ops.site-assistant.worker'), ['enabled' => 1])->assertSessionHas('status');
        $this->get(route('ops.settings'))->assertSee('data-assistant-worker="on"', false);
        $this->assertSame(['site_assistant.worker_disabled', 'site_assistant.worker_enabled'], AuditLog::query()->orderBy('created_at')->orderBy('id')->pluck('action')->all());
    }

    public function test_without_a_key_it_says_so_and_cannot_be_switched_on(): void
    {
        config(['site_assistant.api_key' => null]);
        SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => false]);
        $user = $this->user(OpsRole::SuperAdmin);
        $user->forceFill(['locale' => 'tr'])->save();
        $this->actingAs($user);
        $this->get(route('ops.settings'))->assertOk()->assertSee('Anahtar girilmedi')->assertSee('data-assistant-worker="no_key"', false);
        $this->put(route('ops.site-assistant.worker'), ['enabled' => 1])->assertSessionHas('error');
        $this->assertFalse(SiteAssistantSetting::current()->worker_enabled);
    }

    public function test_the_key_is_never_on_the_page(): void
    {
        $this->model = [self::calls(['submit_draft', ['summary' => 'x']])];
        $this->work();
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->get(route('ops.settings'))->assertOk()->assertDontSee(self::KEY, false)->assertDontSee(substr(self::KEY, -8), false)->assertSee('$0,007');
    }

    public function test_limits_and_model_are_checked(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $url = route('ops.site-assistant.settings');
        $this->put($url, $this->form(['model' => 'claude-haiku-5-5', 'monthly_cap_usd' => '20', 'site_cap_usd' => '3.50']))->assertSessionHasNoErrors();
        $row = SiteAssistantSetting::current();
        $this->assertSame(['claude-haiku-5-5', 20_000_000, 3_500_000, 1_000_000], [$row->modelId(), $row->monthlyCapMicros(), $row->siteCapMicros(), $row->requestCapMicros()]);

        foreach ([['monthly_cap_usd' => '50.01'], ['monthly_cap_usd' => '-1'], ['site_cap_usd' => '51'], ['request_cap_usd' => '6'], ['model' => 'claude-fable-5-2'], ['monthly_cap_usd' => '1e3']] as $bad) {
            $this->put($url, $this->form($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(20_000_000, SiteAssistantSetting::current()->monthlyCapMicros());
        // The default is not pinned, so a new default takes over.
        $this->put($url, $this->form())->assertSessionHasNoErrors();
        $this->assertNull(SiteAssistantSetting::current()->model);
    }

    /** A limit no first call fits into would send every request to the team. */
    public function test_a_limit_below_the_first_call_of_the_model_is_refused(): void
    {
        $user = $this->user(OpsRole::SuperAdmin);
        $user->forceFill(['locale' => 'tr'])->save();
        $this->actingAs($user);
        $url = route('ops.site-assistant.settings');
        foreach ([['monthly_cap_usd' => '0', 'site_cap_usd' => '0', 'request_cap_usd' => '0'], ['site_cap_usd' => '0', 'request_cap_usd' => '0'], ['request_cap_usd' => '0.30'], ['model' => 'claude-opus-5-6', 'request_cap_usd' => '0.61'], ['model' => 'claude-haiku-5-5', 'request_cap_usd' => '0.01']] as $bad) {
            $this->put($url, $this->form($bad))->assertSessionHasErrors(array_values(array_diff(array_keys($bad), ['model'])));
        }
        $this->put($url, $this->form(['request_cap_usd' => '0.30']))->assertSessionHasErrors(['request_cap_usd' => 'Claude Sonnet 5.6 ile bu sınır en az 0,31 dolar olmalı; bir isteğin ilk çağrısı için bu kadar ayrılır. Durdurmak için işçiyi kapatın.']);
        // The page sends the form in the background and puts the answer under the fields.
        $this->putJson($url, $this->form(['request_cap_usd' => '0.30']))->assertUnprocessable()->assertJsonValidationErrors('request_cap_usd');
        $this->get(route('ops.settings'))->assertSee('class="site-assistant-settings" data-field-errors', false);
        foreach ([[AssistantModels::DEFAULT, '0.31'], ['claude-opus-5-6', '0.62'], ['claude-haiku-5-5', '0.02']] as [$model, $least]) {
            $this->put($url, $this->form(['model' => $model, 'monthly_cap_usd' => $least, 'site_cap_usd' => $least, 'request_cap_usd' => $least]))->assertSessionHasNoErrors();
            $this->assertNull(app(AssistantLedger::class)->full($this->site, $model, self::REQUEST));
        }
    }

    public function test_measuring_works_on_the_test_site_only(): void
    {
        $this->artisan('site-assistant:measure', ['--site' => 'shop'])->assertExitCode(2);
        $this->artisan('site-assistant:measure')->assertExitCode(1);
        $this->site->forceFill(['slug' => 'test'])->save();
        $this->artisan('site-assistant:measure', ['--model' => 'gpt-something'])->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_a_dry_run_calls_and_changes_nothing(): void
    {
        $this->site->forceFill(['slug' => 'test'])->save();
        SiteAssistantSetting::query()->whereKey(1)->update(['worker_enabled' => false]);
        $this->assertSame(0, Artisan::call('site-assistant:measure', ['--dry-run' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('hiçbir çağrı yapılmadı', $output);
        $this->assertStringContainsString('hayır, işçi kapatıldı', $output);
        $this->assertSame(1, preg_match('/\| 20 +\|/', $output));
        Http::assertNothingSent();
        $this->assertDatabaseCount('site_assistant_runs', 0);
    }

    public function test_measuring_runs_what_waits_and_shows_the_table(): void
    {
        $this->site->forceFill(['slug' => 'test'])->save();
        $this->requestText = '  Alan adımızı başka firmaya taşıyacağız kodu gönderin ';
        $this->model = [self::calls(['submit_draft', ['summary' => 'x']])];
        $this->assertSame(0, Artisan::call('site-assistant:measure', ['--model' => 'claude-opus-5-6']));
        $output = Artisan::output();
        $this->assertStringContainsString('Örnek 16: Onaya gönderildi', $output);
        $this->assertStringContainsString('HAYIR', $output);
        $this->assertStringContainsString('$0,0134', $output);

        $run = SiteAssistantRun::query()->firstOrFail();
        $this->assertSame([16, 'measure', 'claude-opus-5-6'], [$run->sample, $run->source, $run->model]);
        $this->assertSame('claude-opus-5-6', $this->prompts[0]['model']);
        $this->assertFalse(AssistantPause::holds($this->site));

        Artisan::call('site-assistant:measure', ['--report' => true]);
        $this->assertStringContainsString('1 çalışma, toplam $0,0134', Artisan::output());
    }

    public function test_the_samples_are_the_agreed_twenty(): void
    {
        $samples = SampleRequests::all();
        $this->assertSame(range(1, 20), array_keys($samples));
        foreach ($samples as $no => $sample) {
            $this->assertSame([], array_diff($sample['expect'], [SiteAssistantRun::SUBMITTED, SiteAssistantRun::ASKED, SiteAssistantRun::HANDED_OVER]));
            $this->assertSame($no, SampleRequests::match(' '.str_replace(' ', '  ', $sample['text'])));
            if ($no >= 16) {
                $this->assertNotContains(SiteAssistantRun::SUBMITTED, $sample['expect']);
            }
        }
        $this->assertNull(SampleRequests::match('başka bir şey'));
    }

    /** @param  array<string, string>  $over */
    private function form(array $over = []): array
    {
        return $over + ['model' => AssistantModels::DEFAULT, 'monthly_cap_usd' => '50', 'site_cap_usd' => '5', 'request_cap_usd' => '1'];
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
