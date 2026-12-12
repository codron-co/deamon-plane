<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Jobs\PushSiteEntitlementsJob;
use App\Models\AuditLog;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SitePackageRequest;
use App\Models\User;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SitePackageRequestPlan;
use App\Services\SitePackages\SitePackageRequestRefused;
use Illuminate\Support\Facades\Queue;

class SitePackageRequestOpsTest extends SitePackageRequestTestCase
{
    private function seen(SitePackageRequest $request): string
    {
        return SitePackageRequestPlan::for($request->fresh())->token();
    }

    private function agreement(Site $site): SiteAgreement
    {
        return SiteAgreement::query()->with(['package', 'addons.addon'])->where('site_id', $site->id)->sole();
    }

    public function test_approving_adds_units_and_keeps_the_terms(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site, 'kurumsal', [
            'mode' => 'enforce', 'discount_type' => 'percent', 'discount_value' => '10', 'note' => 'Özel anlaşma', 'starts_at' => '2026-01-01', 'ends_at' => '2027-01-01',
        ]);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 3, 'unit_price' => '100.00'], null, null);
        $revision = $this->agreement($site)->revision;
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 2, 'ek-depolama' => 1]);
        $admin = $this->user(OpsRole::SuperAdmin);
        Queue::fake();

        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])
            ->assertRedirect(route('ops.site-package-requests.show', $request))->assertSessionHas('status');

        $agreement = $this->agreement($site);
        $this->assertSame('kurumsal-plus', $agreement->package->slug);
        $this->assertSame(['ek-depolama' => 1, 'ek-dil' => 5], $agreement->addons->mapWithKeys(fn ($row) => [$row->addon->slug => $row->quantity])->sortKeys()->all());
        // Same period: the special unit price of the add-on stays, so does everything else.
        $this->assertSame('100.00', $agreement->addons->firstWhere('addon.slug', 'ek-dil')->unit_price);
        $this->assertSame(['enforce', 'percent', '10.00', 'Özel anlaşma', '2026-01-01', '2027-01-01'], [
            $agreement->mode, $agreement->discount_type, $agreement->discount_value, $agreement->note, $agreement->starts_at->toDateString(), $agreement->ends_at->toDateString(),
        ]);
        $this->assertSame($revision + 1, $agreement->revision);
        Queue::assertPushed(PushSiteEntitlementsJob::class, 1);

        $request->refresh();
        $this->assertSame(['approved', null, $admin->id], [$request->status, $request->open_site_id, $request->decided_by]);
        $this->assertSame($admin->id, AuditLog::query()->where('action', 'site.package_request.approved')->sole()->actor_user_id);
        $this->assertSame('kurumsal-plus', AuditLog::query()->where('action', 'site.agreement.updated')->latest('id')->first()->after['package']);

        $this->cms('GET', '/options', $site)->assertOk()->assertJsonPath('last_request.status', 'approved')->assertJsonPath('current.slug', 'kurumsal-plus');
    }

    public function test_special_prices_that_go_back_are_shown_before_and_cleared_after(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['package_price' => '800.00', 'discount_type' => 'fixed', 'discount_value' => '50.00']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1, 'unit_price' => '100.00'], null, null);
        $request = $this->ask($site, 'kurumsal', ['ek-dil' => 1], 'yearly');
        $admin = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()
            ->assertSeeInOrder([
                '<li>'.__('site_package_requests.detail.reset_package_price', ['amount' => '800']).'</li>',
                '<li>'.__('site_package_requests.detail.reset_discount_value', ['amount' => '50']).'</li>',
                '<li>'.__('site_package_requests.detail.reset_unit_price', ['name' => 'Ek Dil', 'amount' => '100']).'</li>',
            ], false)
            ->assertDontSee('site_package_requests.', false);
        // Looking changes nothing.
        $this->assertSame('800.00', $this->agreement($site)->package_price);
        $this->assertSame('100.00', $this->agreement($site)->addons->first()->unit_price);

        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])
            ->assertSessionHas('status', fn (string $message): bool => str_contains($message, '800,00'));

        $agreement = $this->agreement($site);
        $this->assertSame(['kurumsal', 'yearly', null, 'none', null], [$agreement->package->slug, $agreement->period, $agreement->package_price, $agreement->discount_type, $agreement->discount_value]);
        $this->assertSame([2, null], [$agreement->addons->first()->quantity, $agreement->addons->first()->unit_price]);
    }

    public function test_add_ons_alone_leave_the_period_and_every_price(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly', 'package_price' => '8000.00', 'discount_type' => 'fixed', 'discount_value' => '50.00']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1, 'unit_price' => '100.00'], null, null);
        // The CMS sent another period than the one agreed.
        $request = $this->ask($site, null, ['ek-dil' => 2], 'monthly');
        $this->assertSame(['yearly', '3000.00'], [$request->period, $request->total]);

        // The period may also change while the request waits.
        $this->agree($site, 'kurumsal', ['period' => 'monthly', 'package_price' => '700.00', 'discount_type' => 'fixed', 'discount_value' => '20.00']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1, 'unit_price' => '90.00'], null, null);
        $plan = SitePackageRequestPlan::for($request->fresh());
        $this->assertSame([[], 'monthly'], [$plan->resets, $plan->after->period]);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->post(route('ops.site-package-requests.approve', $request), ['seen' => $plan->token()])->assertSessionHas('status');

        $agreement = $this->agreement($site);
        $this->assertSame(['kurumsal', 'monthly', '700.00', 'fixed', '20.00'], [$agreement->package->slug, $agreement->period, $agreement->package_price, $agreement->discount_type, $agreement->discount_value]);
        $this->assertSame([3, '90.00'], [$agreement->addons->sole()->quantity, $agreement->addons->sole()->unit_price]);
        $this->assertSame('monthly', AuditLog::query()->where('action', 'site.package_request.approved')->sole()->after['period']);
    }

    public function test_a_list_price_that_changed_since_the_request_is_spelled_out(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 2]);
        $admin = $this->user(OpsRole::SuperAdmin);
        $show = route('ops.site-package-requests.show', $request);

        $this->actingAs($admin)->get($show)->assertOk()->assertDontSee('data-package-request-repriced', false);
        $this->assertSame([], $this->mcp($admin, 'get_site_package_request', ['request' => $request->reference])['structuredContent']['change']['list_price_changes']);

        $seen = $this->seen($request);
        $this->package('kurumsal-plus')->update(['price_monthly' => '3000.00']);
        app()->setLocale('tr');
        $admin->forceFill(['locale' => 'tr'])->save();
        $total = 'Liste fiyatı değişti: 2.301 → 3.301 TRY / ay';
        $item = 'Kurumsal+ liste fiyatı: 2.000 → 3.000 TRY / ay';
        $this->actingAs($admin)->get($show)->assertOk()
            ->assertSeeInOrder(['<li data-package-request-repriced>'.$total.'</li>', '<li data-package-request-repriced>'.$item.'</li>'], false);
        // The total alone says it in the confirm window.
        $this->assertSame([$total], $this->confirmWindow($admin, $request)['notes']);

        $change = $this->mcp($admin, 'get_site_package_request', ['request' => $request->reference])['structuredContent']['change'];
        $this->assertSame(['name' => 'Kurumsal+', 'then' => ['price' => '2000.00', 'currency' => 'TRY', 'period' => 'monthly'], 'now' => ['price' => '3000.00', 'currency' => 'TRY', 'period' => 'monthly']], $change['list_price_changes'][0]);
        $this->assertSame(['total', '2301.00', '3301.00'], [$change['list_price_changes'][1]['name'], $change['list_price_changes'][1]['then']['price'], $change['list_price_changes'][1]['now']['price']]);
        $this->assertSame($total."\n".$item, $change['list_price_note']);

        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $seen])->assertSessionHas('error');

        // A price taken away is "not set", not zero; another currency is a change too.
        $this->package('kurumsal-plus')->update(['price_monthly' => null]);
        $this->assertSame('Kurumsal+ liste fiyatı: 2.000 TRY / ay → fiyat girilmedi', SitePackageRequestPlan::for($request->fresh())->priceLines()[1]);
        $this->package('kurumsal-plus')->update(['price_monthly' => '2000.00', 'currency' => 'USD']);
        $this->assertContains('Kurumsal+ liste fiyatı: 2.000 TRY / ay → 2.000 USD / ay', SitePackageRequestPlan::for($request->fresh())->priceLines());
    }

    public function test_the_confirm_window_lists_the_change_line_by_line(): void
    {
        $this->prices();
        app()->setLocale('tr');
        $admin = $this->user(OpsRole::SuperAdmin);
        $admin->forceFill(['locale' => 'tr'])->save();
        $site = $this->site(['name' => 'Acme "<b>İnşaat</b>" & Oğulları']);
        $this->agree($site, 'kurumsal', ['package_price' => '800.00', 'discount_type' => 'percent', 'discount_value' => '10']);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 1], null, null);
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 2]);

        $window = $this->confirmWindow($admin, $request);
        // 2.000 + 3 x 150,50, less 10%: what the "after" column shows, not the list price of the request.
        $this->assertSame([
            ['Site', 'Acme "<b>İnşaat</b>" & Oğulları'],
            ['Paket', 'Kurumsal+'],
            ['Eklenti', "Ek Dil\u{00A0}+2"],
            ['Dönem', 'Aylık'],
            ['Toplam', '2.206,35 TRY / ay'],
        ], $window['rows']);
        $this->assertSame(['Özel paket fiyatı (800) liste fiyatına döner'], $window['notes']);
        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertDontSee('<b>İnşaat</b>', false);
        $this->cms('POST', '/requests/'.$request->id.'/cancel', $site)->assertOk();

        // Add-ons alone: no package line.
        $window = $this->confirmWindow($admin, $this->ask($site, null, ['ek-dil' => 1]));
        $this->assertSame(['Site', 'Eklenti', 'Dönem', 'Toplam'], array_column($window['rows'], 0));
        $this->assertSame([], $window['notes']);
    }

    /**
     * @return array{rows: list<array{string, string}>, notes: list<string>}
     */
    private function confirmWindow(User $user, SitePackageRequest $request): array
    {
        $html = (string) $this->actingAs($user)->get(route('ops.site-package-requests.show', $request))->assertOk()->getContent();
        $read = static function (string $attribute) use ($html): array {
            preg_match('/ '.$attribute.'="([^"]*)"/', $html, $found);

            return json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        };

        return ['rows' => $read('data-confirm-rows'), 'notes' => $read('data-confirm-notes')];
    }

    public function test_a_catalog_edit_while_the_page_is_open_is_shown_before_it_applies(): void
    {
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 1]);
        $admin = $this->user(OpsRole::SuperAdmin);
        $plus = $this->package('kurumsal-plus');

        $edits = [
            'modules' => fn () => $plus->update(['modules' => array_values(array_diff($plus->modules, ['blog']))]),
            'every module' => fn () => $plus->update(['all_modules' => true]),
            'limit' => fn () => $plus->update(['page_limit' => 49]),
            'module limit' => fn () => $plus->update(['module_limits' => ['bot-shield' => ['crawler_keys' => 2]]]),
            'add-on limit' => fn () => $this->addon('ek-dil')->update(['limits' => ['languages' => 2]]),
            'package in use' => fn () => $this->package('kurumsal')->update(['page_limit' => 14]),
        ];
        foreach ($edits as $what => $edit) {
            $panel = $this->seen($request);
            $mcp = $this->mcp($admin, 'get_site_package_request', ['request' => $request->reference])['structuredContent']['change']['seen'];
            $edit();
            $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $panel])
                ->assertSessionHas('error', __('site_package_requests.errors.changed'));
            $this->assertTrue($this->mcp($admin, 'approve_site_package_request', ['request' => $request->reference, 'seen' => $mcp])['isError'] ?? false, $what);
            $this->assertTrue($request->refresh()->isWaiting(), $what);
        }

        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])->assertSessionHas('status');
    }

    public function test_the_lost_module_warning_says_what_happens_to_open_modules(): void
    {
        foreach (['enforce', 'observe'] as $index => $mode) {
            $site = $this->site(['slug' => 'shop'.$index, 'primary_domain' => 'shop'.$index.'.example.test']);
            $this->agree($site, 'kurumsal-plus', ['mode' => $mode]);
            $request = $this->ask($site, 'kurumsal');

            $line = __('site_package_requests.detail.lost_'.$mode);
            $admin = $this->user(OpsRole::SuperAdmin);
            $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()->assertSee('<li>'.e($line).'</li>', false);
            $this->assertSame($line, last($this->confirmWindow($admin, $request)['notes']));
        }
    }

    public function test_the_first_package_of_a_site_starts_an_agreement(): void
    {
        $site = $this->site();
        $request = $this->ask($site, 'kurumsal', ['ek-dil' => 1], 'yearly');

        $this->actingAs($this->user(OpsRole::SuperAdmin))->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])->assertSessionHas('status');

        $agreement = $this->agreement($site);
        $this->assertSame(['kurumsal', 'yearly', 'observe', 1, 1], [$agreement->package->slug, $agreement->period, $agreement->mode, $agreement->revision, $agreement->addons->count()]);
    }

    public function test_a_request_is_applied_once(): void
    {
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site, null, ['ek-dil' => 2]);
        $admin = $this->user(OpsRole::SuperAdmin);
        $seen = $this->seen($request);
        $manager = app(SiteAgreementManager::class);
        // Two tabs loaded the same waiting row.
        $first = $request->fresh();
        $second = $request->fresh();

        $manager->applyRequest($first, $seen, $admin, null);
        try {
            $manager->applyRequest($second, $seen, $admin, null);
            $this->fail('Applied twice.');
        } catch (SitePackageRequestRefused $refused) {
            $this->assertSame(__('site_package_requests.errors.closed'), $refused->getMessage());
        }
        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $seen])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('ops.site-package-requests.decline', $request), ['reason' => 'Geç kaldı'])->assertSessionHas('error');

        $this->assertSame(2, $this->agreement($site)->addons->sole()->quantity);
        $this->assertSame('approved', $request->refresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'site.package_request.approved')->count());
    }

    public function test_nothing_is_applied_when_something_changed_since_the_user_looked(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site);
        $admin = $this->user(OpsRole::SuperAdmin);

        $changes = [
            fn () => $this->agree($site, 'kurumsal', ['package_price' => '1.00']),
            fn () => $this->package('kurumsal-plus')->update(['price_monthly' => '9.00']),
            fn () => $this->sendReceipt($site, $request->id, $this->pdf())->assertOk(),
        ];
        foreach ($changes as $change) {
            $seen = $this->seen($request);
            $change();
            $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $seen])
                ->assertSessionHas('error', __('site_package_requests.errors.changed'));
        }
        $this->actingAs($admin)->postJson(route('ops.site-package-requests.approve', $request))->assertStatus(422);

        $this->assertSame('kurumsal', $this->agreement($site)->package->slug);
        $this->assertTrue($request->refresh()->isWaiting());
    }

    public function test_a_request_that_no_longer_fits_the_catalog_is_not_applied(): void
    {
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 1]);
        $admin = $this->user(OpsRole::SuperAdmin);
        $this->package('kurumsal-plus')->update(['is_active' => false]);

        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()
            ->assertSee(__('site_package_requests.blockers.item', ['name' => 'Kurumsal+']))
            ->assertDontSee(route('ops.site-package-requests.approve', $request), false);
        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])->assertSessionHas('error');

        // Deleted from the catalog: the snapshot still says what was asked.
        $this->package('kurumsal-plus')->delete();
        $this->actingAs($admin)->get(route('ops.site-package-requests.show', $request))->assertOk()->assertSee('Kurumsal+');
        $this->actingAs($admin)->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])->assertSessionHas('error');

        $this->assertSame('kurumsal', $this->agreement($site)->package->slug);
        $this->assertCount(0, $this->agreement($site)->addons);
    }

    public function test_the_sum_of_units_has_a_ceiling(): void
    {
        $site = $this->site();
        $this->agree($site);
        app(SiteAgreementManager::class)->saveAddon($site, $this->addon('ek-dil'), ['quantity' => 9999], null, null);
        $request = $this->ask($site, null, ['ek-dil' => 2]);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->post(route('ops.site-package-requests.approve', $request), ['seen' => $this->seen($request)])->assertSessionHas('error');
        $this->assertSame(9999, $this->agreement($site)->addons->sole()->quantity);
    }

    public function test_declining_needs_a_reason_the_site_can_read(): void
    {
        $site = $this->site();
        $request = $this->ask($site);
        $admin = $this->user(OpsRole::SuperAdmin);

        $this->actingAs($admin)->postJson(route('ops.site-package-requests.decline', $request), ['reason' => ''])->assertStatus(422);
        $this->assertTrue($request->refresh()->isWaiting());

        $this->actingAs($admin)->post(route('ops.site-package-requests.decline', $request), ['reason' => 'Ödeme bekleniyor.'])->assertSessionHas('status');
        $this->cms('GET', '/options', $site)->assertOk()->assertJsonPath('last_request.status', 'declined')->assertJsonPath('last_request.decision_note', 'Ödeme bekleniyor.');
        $this->assertSame(0, SiteAgreement::query()->count());
        $this->assertSame('Ödeme bekleniyor.', AuditLog::query()->where('action', 'site.package_request.declined')->sole()->after['reason']);
    }

    public function test_who_may_read_decide_and_download(): void
    {
        $site = $this->site();
        $request = $this->ask($site);
        $this->sendReceipt($site, $request->id, $this->pdf())->assertOk();
        $seen = $this->seen($request);

        $this->get(route('ops.site-package-requests.receipt', $request))->assertRedirect();
        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('ops.site-package-requests.index'))->assertOk()->assertSee($request->reference);
            $this->actingAs($user)->get(route('ops.site-package-requests.show', $request))->assertOk()
                ->assertDontSee(route('ops.site-package-requests.approve', $request), false)
                ->assertDontSee(route('ops.site-package-requests.decline', $request), false);
            $this->actingAs($user)->post(route('ops.site-package-requests.approve', $request), ['seen' => $seen])->assertForbidden();
            $this->actingAs($user)->post(route('ops.site-package-requests.decline', $request), ['reason' => 'Olmaz bu'])->assertForbidden();
        }
        $this->assertTrue($request->refresh()->isWaiting());

        $this->actingAs($this->user(OpsRole::Viewer))->get(route('ops.site-package-requests.receipt', $request))->assertForbidden();
        $file = $this->actingAs($this->user(OpsRole::Operator))->get(route('ops.site-package-requests.receipt', $request))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$request->reference.'-dekont.pdf"');
        $this->assertSame($this->pdf(), $file->getContent());
        $this->assertSame(1, AuditLog::query()->where('action', 'site.package_request.receipt_downloaded')->count());
    }

    public function test_a_request_without_a_receipt_has_nothing_to_download(): void
    {
        $request = $this->ask($this->site());

        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.site-package-requests.receipt', $request))->assertNotFound();
    }

    public function test_the_list_searches_filters_and_counts(): void
    {
        $site = $this->site();
        $declined = $this->ask($site);
        $admin = $this->user(OpsRole::SuperAdmin);
        $this->actingAs($admin)->post(route('ops.site-package-requests.decline', $declined), ['reason' => 'Ödeme yok'])->assertSessionHas('status');
        $open = $this->ask($this->site(['slug' => 'bakery', 'name' => 'Fırın', 'primary_domain' => 'bakery.example.test']), 'kurumsal', ['ek-dil' => 1]);

        $this->actingAs($admin)->get(route('ops.site-package-requests.index'))->assertOk()
            ->assertSeeInOrder([$open->reference, $declined->reference])
            ->assertSee(__('site_package_requests.waiting_title'))
            ->assertDontSee('site_package_requests.', false);
        $this->actingAs($admin)->get(route('ops.site-package-requests.index', ['status' => 'declined']))->assertOk()->assertSee($declined->reference)->assertDontSee($open->reference);
        $this->actingAs($admin)->get(route('ops.site-package-requests.index', ['status' => 'waiting']))->assertOk()->assertSee($open->reference)->assertDontSee($declined->reference);
        $this->actingAs($admin)->get(route('ops.site-package-requests.index', ['q' => 'bakery']), ['X-Ops-List-Fragment' => 'region'])->assertOk()
            ->assertSee($open->reference)->assertDontSee($declined->reference)->assertDontSee('ops-sidebar', false);
        $this->actingAs($admin)->get(route('ops.site-package-requests.index', ['q' => '%']))->assertOk()->assertDontSee($open->reference);

        $this->actingAs($admin)->get(route('ops.sites.show', $open->site))->assertOk()->assertSee('data-package-open-request="'.$open->reference.'"', false);
        $this->actingAs($admin)->get(route('ops.sites.show', $site))->assertOk()->assertDontSee('data-package-open-request', false);
    }

    public function test_customer_text_is_escaped(): void
    {
        $site = $this->site();
        $request = $this->ask($site, 'kurumsal', [], 'monthly', ['note' => '<script>alert(1)</script>', 'contact_name' => '<b>x</b>', 'contact_phone' => '"><img src=x>']);

        $this->actingAs($this->user(OpsRole::SuperAdmin))->get(route('ops.site-package-requests.show', $request))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<b>x</b>', false)->assertDontSee('<img src=x>', false);
    }

    public function test_the_mcp_tools_read_and_decide_without_the_receipt(): void
    {
        $this->prices();
        $site = $this->site();
        $this->agree($site);
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 1]);
        $this->sendReceipt($site, $request->id, $this->pdf())->assertOk();
        $admin = $this->user(OpsRole::SuperAdmin);
        $operator = $this->user(OpsRole::Operator);

        $list = $this->mcp($operator, 'list_site_package_requests', ['status' => 'waiting'], ['read']);
        $this->assertSame([$request->reference, 'shop', true], [$list['structuredContent']['requests'][0]['reference'], $list['structuredContent']['requests'][0]['site'], $list['structuredContent']['requests'][0]['has_receipt']]);

        $one = $this->mcp($operator, 'get_site_package_request', ['request' => strtolower($request->reference)], ['read']);
        $this->assertSame('application/pdf', $one['structuredContent']['request']['receipt']['type']);
        $this->assertSame('1000.00', $one['structuredContent']['change']['now']['pricing']['total']);
        $this->assertSame('2150.50', $one['structuredContent']['change']['after']['pricing']['total']);
        $this->assertStringNotContainsString(base64_encode($this->pdf()), (string) json_encode($one, JSON_UNESCAPED_SLASHES));

        $seen = $one['structuredContent']['change']['seen'];
        $this->assertTrue($this->mcp($operator, 'approve_site_package_request', ['request' => $request->id, 'seen' => $seen])['isError'] ?? false);
        $this->assertTrue($this->mcp($admin, 'approve_site_package_request', ['request' => $request->id, 'seen' => $seen], ['read'])['isError'] ?? false);
        $this->assertTrue($this->mcp($admin, 'approve_site_package_request', ['request' => $request->id, 'seen' => 'x'])['isError'] ?? false);
        $this->assertTrue($request->refresh()->isWaiting());

        $this->assertFalse($this->mcp($admin, 'approve_site_package_request', ['request' => $request->id, 'seen' => $seen])['isError'] ?? false);
        $this->assertSame('kurumsal-plus', $this->agreement($site)->package->slug);

        $next = $this->ask($site, null, ['ek-dil' => 1]);
        $this->assertTrue($this->mcp($operator, 'decline_site_package_request', ['request' => $next->reference, 'reason' => 'Ödeme gelmedi'])['isError'] ?? false);
        $this->assertFalse($this->mcp($admin, 'decline_site_package_request', ['request' => $next->reference, 'reason' => 'Ödeme gelmedi'])['isError'] ?? false);
        $this->assertSame('declined', $next->refresh()->status);
    }

    public function test_the_mcp_tool_takes_a_package_away(): void
    {
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['note' => 'Koşul']);

        $all = ['read', 'write', 'danger'];
        $this->assertTrue($this->mcp($this->user(OpsRole::Operator), 'remove_site_package', ['site' => 'shop'], $all)['isError'] ?? false);
        $this->assertTrue($this->agreement($site)->isAssigned());

        $admin = $this->user(OpsRole::SuperAdmin);
        // A token that may write is not enough.
        $this->assertTrue($this->mcp($admin, 'remove_site_package', ['site' => 'shop'])['isError'] ?? false);
        $this->assertTrue($this->agreement($site)->isAssigned());
        $this->assertFalse($this->mcp($admin, 'remove_site_package', ['site' => 'shop'], $all)['isError'] ?? false);
        $this->assertFalse($this->agreement($site)->isAssigned());
        $this->assertNull($this->agreement($site)->note);
        $this->assertTrue($this->mcp($admin, 'remove_site_package', ['site' => 'shop'], $all)['isError'] ?? false);

        [, $plain] = McpToken::issue($admin, 'agent', $all);
        $tools = collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$plain])->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools['remove_site_package']['annotations']['destructiveHint']);
        $this->assertFalse($tools['approve_site_package_request']['annotations']['destructiveHint']);
    }
}
