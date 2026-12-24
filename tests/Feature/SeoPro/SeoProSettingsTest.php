<?php

namespace Tests\Feature\SeoPro;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use Illuminate\Support\Facades\Http;

class SeoProSettingsTest extends SeoProTestCase
{
    public function test_operators_read_and_only_the_super_admin_changes(): void
    {
        $this->configure();
        $this->get(route('ops.seo-pro.edit'))->assertRedirect(route('login'));

        $this->actingAs($this->user(OpsRole::Viewer));
        $this->get(route('ops.seo-pro.edit'))->assertForbidden();
        $this->get(route('ops.search-console.edit'))->assertOk()->assertDontSee(route('ops.seo-pro.edit'));

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $this->actingAs($this->user($role));
            $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => 100])->assertForbidden();
            $this->put(route('ops.seo-pro.provider', 'openai'), ['enabled' => 0])->assertForbidden();
            $this->post(route('ops.seo-pro.test', 'openai'))->assertForbidden();
        }
        $page = $this->get(route('ops.seo-pro.edit'))->assertOk()->assertDontSee(route('ops.seo-pro.test', 'openai'));
        $this->assertNoSecret((string) $page->getContent());
        $this->assertSame(5.0, SeoProSetting::current()->daily_cap_usd);
        $this->assertTrue(SeoProProvider::named('openai')->enabled);
        Http::assertNothingSent();
    }

    public function test_keys_are_stored_encrypted_kept_when_blank_and_never_shown(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $save = fn (string $provider, array $data) => $this->put(route('ops.seo-pro.provider', $provider), $data + ['enabled' => 1])->assertRedirect(route('ops.seo-pro.edit'))->assertSessionHasNoErrors();
        $save('dataforseo', ['login' => 'fake-login@example.test', 'secret' => 'fake-dataforseo-secret']);
        $save('dataforseo', ['login' => '', 'secret' => '', 'enabled' => 0]);
        $save('openai', ['secret' => 'fake-openai-secret', 'model' => 'gpt-6.1-terra']);
        $save('anthropic', ['secret' => 'fake-anthropic-secret', 'model' => config('seo_pro.engines.anthropic.model')]);

        $data = SeoProProvider::named('dataforseo');
        $this->assertSame(['fake-login@example.test', 'fake-dataforseo-secret', false, 'off'], [$data->login, $data->secret, $data->enabled, $data->state()]);
        $this->assertSame(['gpt-6.1-terra', null], [SeoProProvider::named('openai')->model, SeoProProvider::named('anthropic')->model]);
        $this->assertNoSecret((string) json_encode(SeoProProvider::query()->toBase()->get()));
        $this->assertNoSecret((string) json_encode(SeoProProvider::query()->get()));
        $this->assertSame(4, AuditLog::query()->where('action', 'seo_pro.provider_updated')->count());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());
        $this->assertNoSecret((string) $this->get(route('ops.seo-pro.edit'))->assertOk()->assertSee('gpt-6.1-terra')->getContent());

        // A refused value is not written back into the page either.
        $this->from(route('ops.seo-pro.edit'))->followingRedirects()
            ->put(route('ops.seo-pro.provider', 'openai'), ['enabled' => 1, 'secret' => 'fake openai-secret', 'model' => 'x y'])
            ->assertOk()->assertDontSee('fake openai-secret');
        $this->put('/seo-pro/providers/grok', ['enabled' => 1])->assertNotFound();
    }

    public function test_gemini_stays_off_until_somebody_turns_it_on(): void
    {
        $this->assertFalse(SeoProProvider::named('gemini')->enabled);
        $this->assertFalse(SeoProProvider::everyone()['gemini']->enabled);
        $this->assertTrue(SeoProProvider::named('openai')->enabled);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->get(route('ops.seo-pro.edit'))->assertOk()->assertSee(__('seo_pro.gemini_terms'));
    }

    public function test_the_cap_is_checked_and_audited(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        foreach ([-1, 1001, 'x', '', 1.234] as $bad) {
            $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => $bad])->assertSessionHasErrors('daily_cap_usd');
        }
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => '12.50'])->assertSessionHasNoErrors();
        $this->assertSame(12_500_000, SeoProSetting::current()->capMicros());
        $this->assertSame([5, 12.5], [AuditLog::query()->sole()->before['daily_cap_usd'], AuditLog::query()->sole()->after['daily_cap_usd']]);
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => '0'])->assertSessionHasNoErrors();
        $this->get(route('ops.seo-pro.edit'))->assertSee(__('seo_pro.today_hint.closed'));
    }

    public function test_the_connection_test_uses_a_harmless_call_and_keeps_the_reason(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->post(route('ops.seo-pro.test', 'openai'))->assertSessionHas('error');
        Http::assertNothingSent();

        $this->configure();
        $checks = [
            'dataforseo' => self::DATA.'appendix/user_data',
            'openai' => 'https://api.openai.com/v1/models/gpt-6-luna',
            'gemini' => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite',
            'anthropic' => 'https://api.anthropic.com/v1/models/claude-haiku-5-5',
            'perplexity' => 'https://api.perplexity.ai/v1/models',
            'pagespeed' => self::PAGESPEED,
        ];
        foreach ($checks as $provider => $url) {
            $this->api[$url] = fn () => Http::response(['error' => ['message' => 'bad key fake-'.$provider.'-secret']], 401);
            $this->post(route('ops.seo-pro.test', $provider))->assertRedirect(route('ops.seo-pro.edit'));
            $this->assertStringContainsString(__('seo_pro.errors.key_refused'), (string) session('error'));
            $this->assertSame(['key_refused', null], [SeoProProvider::named($provider)->last_error, SeoProProvider::named($provider)->checked_at]);
            $this->assertNoSecret((string) $this->get(route('ops.seo-pro.edit'))->assertSee(__('seo_pro.errors.key_refused'))->getContent());

            $this->api[$url] = $provider === 'dataforseo'
                ? ['status_code' => 20000, 'cost' => 0, 'tasks' => [['status_code' => 20000, 'result' => [['money' => ['balance' => 12.5]]]]]]
                : ['id' => 'x'];
            $this->post(route('ops.seo-pro.test', $provider))->assertSessionHas('status');
            $this->assertNull(SeoProProvider::named($provider)->last_error);
            $this->assertNotNull(SeoProProvider::named($provider)->checked_at);
            $this->assertCount(2, $this->sent($url));
        }
        $this->assertSame(12, AuditLog::query()->where('action', 'seo_pro.provider_tested')->count());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());

        $this->api[$checks['dataforseo']] = ['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['money' => ['balance' => 0]]]]]];
        $this->post(route('ops.seo-pro.test', 'dataforseo'));
        $this->assertSame('no_balance', SeoProProvider::named('dataforseo')->last_error);
    }

    public function test_a_new_key_forgets_the_old_error(): void
    {
        $this->configure();
        SeoProProvider::named('openai')->recordError('key_refused');
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->put(route('ops.seo-pro.provider', 'openai'), ['enabled' => 1, 'secret' => ''])->assertSessionHasNoErrors();
        $this->assertSame('broken', SeoProProvider::named('openai')->state());
        $this->put(route('ops.seo-pro.provider', 'openai'), ['enabled' => 1, 'secret' => 'fake-new-secret']);
        $this->assertSame('ready', SeoProProvider::named('openai')->state());
    }

    public function test_the_use_of_the_month_is_listed_per_site(): void
    {
        $this->configure();
        $site = $this->customer();
        $this->api[self::RANK] = $this->data(cost: 0.04);
        $this->rank($site)->assertOk();
        $this->api[self::RANK] = fn () => Http::response('', 500);
        $this->rank($site);

        $this->actingAs($this->user(OpsRole::Operator));
        $this->get(route('ops.seo-pro.edit'))->assertOk()->assertSee('firma')->assertSee('1 / 500')->assertSee('$0,04')->assertSee(__('seo_pro.usage.failed', ['count' => 1]));
        $site->delete();
        $this->get(route('ops.seo-pro.edit'))->assertOk()->assertSee('$0,04');
    }
}
