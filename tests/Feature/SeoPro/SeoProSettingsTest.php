<?php

namespace Tests\Feature\SeoPro;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\SeoProProvider;
use App\Models\SeoProSetting;
use App\Services\SeoPro\SeoPro;
use App\Services\SeoPro\SeoProIncome;
use App\Services\SitePackages\SiteAgreementManager;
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

    public function test_a_refused_form_leaves_no_secret_in_the_session(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->from(route('ops.seo-pro.edit'))
            ->put(route('ops.seo-pro.provider', 'dataforseo'), ['enabled' => 1, 'login' => 'fake-login@example.test', 'secret' => 'fake-dataforseo-secret', 'model' => 'x y'])
            ->assertRedirect(route('ops.seo-pro.edit'))->assertSessionHasErrors('model');
        $this->assertSame('x y', session()->getOldInput('model'));
        $this->assertNoSecret((string) json_encode(session()->all()));

        $this->from(route('ops.search-console.edit'))
            ->put(route('ops.search-console.update'), ['client_id' => 'x y', 'client_secret' => 'fake-openai-secret'])->assertSessionHasErrors('client_id');
        $this->assertNoSecret((string) json_encode(session()->all()));
    }

    public function test_the_worst_month_is_the_dearest_open_measurement_or_the_daily_share(): void
    {
        $this->assertSame(0, SeoPro::worstMonthMicros(500));
        $this->configure(5, 1);
        // A live rank of a CMS that sends no speed is the dearest of the general pool, $0.022.
        $this->assertSame([11_000_000, 31_000_000, 31_000_000, 0], [SeoPro::worstMonthMicros(500), SeoPro::worstMonthMicros(5000), SeoPro::worstMonthMicros(null), SeoPro::worstMonthMicros(0)]);
        // The live pool pays for live ranks only.
        $this->assertSame([3_300_000, 14_300_000, 31_000_000], [SeoPro::worstMonthMicros(0, 150), SeoPro::worstMonthMicros(500, 150), SeoPro::worstMonthMicros(500, null)]);
        SeoProProvider::named('openai')->update(['model' => 'chat-latest']);
        $this->assertSame(31_000_000, SeoPro::worstMonthMicros(500));
        SeoProProvider::query()->whereKeyNot('perplexity')->update(['enabled' => false]);
        $this->assertSame([6_666_667, 6_666_667], [SeoPro::worstMonthMicros(500), SeoPro::worstMonthMicros(500, 150)]);
        $this->actingAs($this->user(OpsRole::Operator));
        $this->get(route('ops.seo-pro.edit'))->assertSee(__('seo_pro.worst_package', ['credits' => '500', 'live' => '0', 'cost' => '$6,67']));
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
            $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => $bad, 'site_daily_cap_usd' => 0])->assertSessionHasErrors('daily_cap_usd');
        }
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => 2, 'site_daily_cap_usd' => 2.01])->assertSessionHasErrors(['site_daily_cap_usd' => __('seo_pro.site_cap_too_high')]);
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => 2])->assertSessionHasErrors('site_daily_cap_usd');
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => '12.50', 'site_daily_cap_usd' => '1.50'])->assertSessionHasNoErrors();
        $this->assertSame(12_500_000, SeoProSetting::current()->capMicros());
        $this->assertSame(1_500_000, SeoProSetting::current()->siteCapMicros());
        $this->assertEquals([['daily_cap_usd' => 5, 'site_daily_cap_usd' => 1, 'usd_try_rate' => null], ['daily_cap_usd' => 12.5, 'site_daily_cap_usd' => 1.5, 'usd_try_rate' => null]], [AuditLog::query()->sole()->before, AuditLog::query()->sole()->after]);
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => '0', 'site_daily_cap_usd' => '0'])->assertSessionHasNoErrors();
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

    public function test_the_profit_is_the_income_less_the_cost_at_the_typed_rate(): void
    {
        $this->configure();
        $site = $this->customer();
        $this->api[self::RANK] = $this->data(cost: 0.5);
        $this->rank($site)->assertOk();
        $manager = app(SiteAgreementManager::class);
        $manager->saveAddon($site, $this->addon('seo-pro-hak-500'), ['quantity' => 2], null, null);
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $page = fn () => $this->get(route('ops.seo-pro.edit'))->assertOk();
        $rate = fn (mixed $value) => $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => 5, 'site_daily_cap_usd' => 1, 'usd_try_rate' => $value]);

        // 1490 + 2 x 590; without a rate there is no profit.
        $page()->assertSee('2.670,00 TRY')->assertSee('$0,50')->assertDontSee('2.649,75 TRY');
        $rate('x')->assertSessionHasErrors('usd_try_rate');
        $rate('0')->assertSessionHasErrors('usd_try_rate');
        $rate('40.5')->assertSessionHasNoErrors();
        $page()->assertSee('20,25 TRY')->assertSee('2.649,75 TRY');
        // The caps alone leave the rate alone, blank clears it.
        $this->put(route('ops.seo-pro.update'), ['daily_cap_usd' => 5, 'site_daily_cap_usd' => 1])->assertSessionHasNoErrors();
        $this->assertSame(40.5, SeoProSetting::current()->usd_try_rate);
        $rate('')->assertSessionHasNoErrors();
        $this->assertNull(SeoProSetting::current()->usd_try_rate);

        // No site ever hears of money.
        $status = (string) $this->cms('GET', '/status', $site)->getContent();
        foreach (['TRY', 'usd', 'dataforseo', 'income', 'profit'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $status);
        }
    }

    public function test_the_income_knows_special_prices_discounts_and_missing_prices(): void
    {
        $site = $this->customer();
        $income = fn (): ?int => SeoProIncome::monthly($site->fresh());
        $manager = app(SiteAgreementManager::class);
        $this->assertSame(149_000, $income());
        $manager->saveAddon($site, $this->addon('seo-pro'), ['unit_price' => '1000.00'], null, null);
        $this->assertSame(100_000, $income());
        $site->agreement()->update(['discount_type' => 'percent', 'discount_value' => '10.00']);
        $this->assertSame(90_000, $income());
        // The packages have no price in the catalog, so a fixed discount cannot be shared out until one is agreed.
        $site->agreement()->update(['discount_type' => 'fixed', 'discount_value' => '400.00', 'package_price' => null]);
        $this->assertNull($income());
        $site->agreement()->update(['package_price' => '1000.00']);
        $this->assertSame(80_000, $income());

        $site->agreement()->update(['discount_type' => 'none', 'period' => 'yearly']);
        $this->assertSame(8_333, $income());
        // The packs have no yearly price yet.
        $manager->saveAddon($site, $this->addon('seo-pro-hak-500'), [], null, null);
        $this->assertNull($income());

        $free = $this->site(['slug' => 'free', 'primary_domain' => 'free.com.tr']);
        $this->assertNull(SeoProIncome::monthly($free));
        $this->agree($free);
        $this->assertNull(SeoProIncome::monthly($free->fresh()));
    }

    public function test_the_page_says_when_data_for_seo_is_not_ready(): void
    {
        $this->actingAs($this->user(OpsRole::Operator));
        $page = fn () => $this->get(route('ops.seo-pro.edit'))->assertOk();
        $page()->assertSee(__('seo_pro.data_hint.missing'));
        $this->configure();
        $page()->assertDontSee(__('seo_pro.data_hint.missing'))->assertDontSee(__('seo_pro.data_state.no_balance'));
        SeoProProvider::named('dataforseo')->recordError('no_balance');
        $page()->assertSee(__('seo_pro.data_state.no_balance'));
        SeoProProvider::named('dataforseo')->update(['enabled' => false]);
        $page()->assertSee(__('seo_pro.data_hint.off'));
    }
}
