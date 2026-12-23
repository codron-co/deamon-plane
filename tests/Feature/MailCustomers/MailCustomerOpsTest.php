<?php

namespace Tests\Feature\MailCustomers;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\ApplyComailPackageJob;
use App\Jobs\RefreshMailCustomerUsageJob;
use App\Models\AuditLog;
use App\Models\MailManager;
use App\Models\MailManagerAccess;
use App\Models\MailPackage;
use App\Models\MailPasswordLink;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\MailCustomers\MailCustomerState;
use App\Services\MailCustomers\MailManagers;
use App\Services\Ops\PaletteSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\TestCase;

/**
 * The staff screens, API mount and MCP tools of mail-only customers (docs/modules/mail-customers.md).
 */
class MailCustomerOpsTest extends TestCase
{
    use BillingTestHelpers;
    use RefreshDatabase;

    private MailPackage $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComail();
        $this->package = $this->starterPackage();
    }

    // ── Permissions and binding ─────────────────────────────────────────

    public function test_every_role_reads_and_only_some_change(): void
    {
        $site = $this->customer();
        $this->mailcow->addMailbox('info@musteri.test');
        $url = '/mail-customers/'.$site->id;
        $writes = [[$url.'/package', ['mail_package_id' => $this->package->id]], [$url.'/open', []], [$url.'/dns/check', []], [$url.'/managers', ['email' => 'a@example.com']], [$url.'/domains', ['domain' => 'ikinci.test']]];
        $dangers = [$url.'/close', $url.'/archive', $url.'/restore'];

        $this->get('/mail-customers')->assertRedirect('/login');
        $this->actingAs($this->opsUser(OpsRole::Viewer));
        $this->get('/mail-customers')->assertOk()->assertDontSee(route('ops.mail-customers.create'));
        $this->get($url)->assertOk()->assertDontSee($url.'/package')->assertDontSee($url.'/close');
        $this->get('/mail-customers/create')->assertForbidden();
        $this->postJson('/mail-customers', [])->assertForbidden();
        foreach ([...$writes, ...array_map(static fn (string $path): array => [$path, []], $dangers)] as [$path, $body]) {
            $this->postJson($path, $body)->assertForbidden();
        }

        $this->actingAs($this->opsUser(OpsRole::Operator));
        $this->get('/mail-customers/create')->assertOk();
        foreach ($writes as [$path, $body]) {
            $this->postJson($path, $body)->assertSuccessful();
        }
        foreach ($dangers as $path) {
            $this->postJson($path)->assertForbidden();
        }
        $this->get($url)->assertOk()->assertDontSee($url.'/close');
    }

    public function test_deamon_sites_are_not_found_here_and_customers_not_under_sites(): void
    {
        $cms = $this->comailSite();
        $customer = $this->customer();
        $this->actingAs($this->opsUser());

        foreach (['', '/api/overview'] as $path) {
            $this->getJson('/mail-customers/'.$cms->id.$path)->assertNotFound();
        }
        foreach (['/package', '/open', '/close', '/archive', '/restore', '/domains', '/dns/check', '/managers'] as $path) {
            $this->postJson('/mail-customers/'.$cms->id.$path)->assertNotFound();
        }
        $this->get('/sites/'.$customer->id)->assertNotFound();
        $this->get('/mail-customers')->assertOk()->assertSee('Müşteri AŞ')->assertDontSee('acme.test');
    }

    // ── List ────────────────────────────────────────────────────────────

    public function test_the_list_filters_on_stored_values_without_calling_mailcow(): void
    {
        $this->customer('tamam.test', 'Tamam', usage: 10);
        $dns = $this->customer('eksik.test', 'Eksik', usage: 10);
        $dns->comailDomains()->update(['dns_check' => json_encode(['records' => [['status' => 'ok'], ['status' => 'missing'], ['status' => 'different']]])]);
        $this->customer('dolan.test', 'Dolan', usage: 95);
        $this->customer('kapali.test', 'Kapalı müşteri')->forceFill(['status' => SiteStatus::Stopped])->save();
        $this->customer('arsiv.test', 'Arşivlenen')->delete();
        $this->customer('devralinan.test', 'Devralınan', active: false);
        $this->actingAs($this->opsUser(OpsRole::Viewer));

        $names = fn (string $query): array => array_column($this->getJson('/mail-customers?'.$query)->assertOk()->json('customers'), 'name');
        $this->assertEqualsCanonicalizing(['Tamam', 'Eksik', 'Dolan', 'Kapalı müşteri', 'Devralınan'], $names(''));
        $this->assertSame(['Eksik'], $names('view=dns'));
        $this->assertSame(['Dolan'], $names('view=full'));
        $this->assertEqualsCanonicalizing(['Kapalı müşteri', 'Arşivlenen', 'Devralınan'], $names('view=closed'));
        $this->assertSame(['Dolan'], $names('q=dolan'));
        $this->assertSame(['Eksik'], $names('q='.urlencode('info@eksik.test')));
        $this->assertSame([], $names('q='.urlencode('%')));

        // Never measured is said so, not shown as zero.
        $this->get('/mail-customers?q=devralinan', ['X-Ops-List-Fragment' => 'region'])->assertOk()
            ->assertSee(__('mail_customers.not_measured'))->assertDontSee('0 / 5')->assertDontSee('<html', false);
        $this->assertNull($this->getJson('/mail-customers?q=devralinan')->json('customers.0.usage'));
        $this->assertSame([], $this->mailcow->paths('GET'));
    }

    public function test_the_usage_job_measures_and_keeps_the_last_value_when_mailcow_is_down(): void
    {
        $site = $this->customer();
        $this->mailcow->addMailbox('info@musteri.test', 1024, 5000);
        $this->mailcow->addMailbox('a@musteri.test', 512, 7000);

        RefreshMailCustomerUsageJob::dispatchAll();
        $site->refresh();
        $this->assertSame([2, 12000, 1536], [(int) $site->comail_mailbox_count, (int) $site->comail_used_bytes, (int) $site->comail_allocated_mb]);

        $this->mailcow->httpStatus = 500;
        $measured = $site->comail_usage_at;
        $this->travel(2)->hours();
        RefreshMailCustomerUsageJob::dispatchAll();
        $this->assertEquals($measured, $site->fresh()->comail_usage_at);
        $this->assertSame(2, (int) $site->fresh()->comail_mailbox_count);
    }

    public function test_each_customer_is_measured_by_its_own_spaced_job(): void
    {
        Queue::fake([RefreshMailCustomerUsageJob::class]);
        $this->comailSite();
        $this->customer('bir.test');
        $this->customer('iki.test');
        $this->customer('arsiv.test')->delete();

        $this->freezeTime();
        $this->assertSame(2, RefreshMailCustomerUsageJob::dispatchAll());
        $delays = Queue::pushed(RefreshMailCustomerUsageJob::class)->map(static fn (RefreshMailCustomerUsageJob $job): int => (int) now()->diffInSeconds($job->delay))->all();
        $this->assertSame([0, RefreshMailCustomerUsageJob::SPACING_SECONDS], $delays);
    }

    // ── Creation ────────────────────────────────────────────────────────

    public function test_a_customer_needs_a_package_and_a_free_real_domain(): void
    {
        $this->comailSite('dolu.test');
        $this->actingAs($this->opsUser(OpsRole::Operator));
        $this->get('/mail-customers/create')->assertOk()->assertSee(__('mail_customers.create.package_pick'));

        $form = ['name' => 'Yeni', 'domain' => 'yeni.test', 'mail_package_id' => $this->package->id];
        $refused = function (array $change, string $field) use ($form): void {
            $this->from('/mail-customers/create')->post('/mail-customers', $change + $form)->assertRedirect('/mail-customers/create')->assertSessionHasErrors($field);
        };
        $refused(['mail_package_id' => ''], 'mail_package_id');
        $refused(['mail_package_id' => MailPackage::query()->create(['is_active' => false, 'slug' => 'eski', 'name' => 'Eski'] + $this->package->only(['mailbox_limit', 'storage_mb', 'mailbox_max_quota_mb', 'alias_limit', 'currency']))->id], 'mail_package_id');
        $refused(['domain' => 'yeni test'], 'domain');
        $refused(['domain' => 'www.yeni.test'], 'domain');
        $refused(['domain' => 'dolu.test'], 'domain');
        $refused(['manager_email' => 'ali@Yeni.test'], 'manager_email');
        $refused(['mailboxes' => [['local_part' => 'a b']]], 'mailboxes.0.local_part');
        $refused(['mailboxes' => [['local_part' => 'info'], ['local_part' => 'INFO']]], 'mailboxes.0.local_part');
        $refused(['mailboxes' => [['local_part' => 'info', 'quota_mb' => 9999999]]], 'mailboxes.0.quota_mb');
        $refused(['mailboxes' => array_map(static fn (int $i): array => ['local_part' => 'k'.$i], range(0, $this->package->mailbox_limit))], 'mailboxes');

        $this->assertSame(0, Site::mailOnly()->count());
        $this->assertSame([], $this->mailcow->paths('POST'));
    }

    public function test_creation_opens_boxes_and_invites_with_links_shown_once(): void
    {
        $user = $this->opsUser(OpsRole::Operator);
        $page = $this->actingAs($user)->post('/mail-customers', [
            'name' => 'Çeyiz Yolu', 'domain' => ' CeyizYolu.test. ', 'mail_package_id' => $this->package->id,
            'mailboxes' => [['local_part' => 'Info', 'quota_mb' => 1024], ['local_part' => '', 'quota_mb' => '']],
            'manager_email' => 'ayse@example.com', 'manager_name' => 'Ayşe',
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('info@ceyizyolu.test')->assertSee('https://posta.codron.co/sifre/', false)->assertSee('https://posta.codron.co/davet/', false);

        $site = Site::mailOnly()->sole();
        $this->assertSame((string) $this->package->id, (string) $site->mail_package_id);
        $this->assertSame(1, (int) $site->comail_mailbox_count);
        $this->assertNotNull($site->comailDomains()->sole()->dns_checked_at);
        $this->assertSame('info@ceyizyolu.test', MailPasswordLink::query()->sole()->address);
        $this->assertSame((string) $user->email, MailPasswordLink::query()->sole()->created_by);

        $audits = AuditLog::query()->where('subject_id', $site->id)->get();
        $this->assertEqualsCanonicalizing(['mail_customer.created', 'comail.mailbox_created', 'comail.password_link_created', 'mail_manager.invited'], $audits->pluck('action')->all());
        $this->assertSame([$user->id], $audits->pluck('actor_user_id')->unique()->values()->all());

        // Neither link nor password is kept: not in the audit, not in the session.
        preg_match_all('~https://posta\.codron\.co/(?:sifre|davet)/([A-Za-z0-9]{40})~', $page->getContent(), $links);
        $this->assertCount(2, array_unique($links[1]));
        foreach (array_unique($links[1]) as $token) {
            $this->assertStringNotContainsString($token, $audits->toJson().json_encode(session()->all()));
        }
        $this->assertStringNotContainsString($this->mailcow->passwords['info@ceyizyolu.test'], $page->getContent().$audits->toJson());
        $this->assertSame([], $this->configurePushes);
    }

    public function test_an_existing_domain_is_adopted_and_what_was_found_is_named(): void
    {
        $this->mailcow->domains['eski.test'] = ['domain_name' => 'eski.test', 'active' => 0, 'active_int' => 0];
        $this->mailcow->addMailbox('info@eski.test', 1024);
        $this->mailcow->addMailbox('satis@eski.test', 1024);

        $answer = $this->actingAs($this->opsUser())->postJson('/mail-customers', [
            'name' => 'Eski', 'domain' => 'eski.test', 'mail_package_id' => $this->package->id,
            'mailboxes' => [['local_part' => 'info'], ['local_part' => 'yeni']],
        ])->assertCreated()->assertJson(['adopted' => true, 'complete' => true, 'customer' => ['state' => 'mail_closed']]);

        $this->assertEqualsCanonicalizing(['info@eski.test', 'satis@eski.test'], $answer->json('found.mailboxes'));
        $this->assertSame(['exists', 'created'], $answer->json('mailboxes.*.status'));
        $this->assertSame(['yeni@eski.test'], $answer->json('once.password_links.*.address'));
        $this->assertSame(0, (int) $this->mailcow->domains['eski.test']['active_int']);
        // The box that was there keeps its password.
        $this->assertCount(1, array_filter($this->mailcow->paths('POST'), static fn (string $path): bool => str_contains($path, 'add/mailbox')));
        $this->assertCount(0, array_filter($this->mailcow->paths('POST'), static fn (string $path): bool => str_contains($path, 'edit/mailbox')));
    }

    public function test_a_failed_mailbox_is_reported_with_its_reason_and_not_as_success(): void
    {
        $this->mailcow->failOn['/add/mailbox'] = 'mailbox_quota_exceeded';
        $form = ['name' => 'Yarım', 'domain' => 'yarim.test', 'mail_package_id' => $this->package->id, 'mailboxes' => [['local_part' => 'info']]];

        $this->actingAs($this->opsUser())->post('/mail-customers', $form)->assertOk()
            ->assertSee(__('mail_customers.created.partly', ['name' => 'Yarım']))
            ->assertDontSee(__('mail_customers.created.done', ['name' => 'Yarım']))
            ->assertDontSee('/sifre/', false);
        $this->assertSame(1, Site::mailOnly()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'comail.mailbox_created')->count());

        $json = $this->postJson('/mail-customers', ['domain' => 'yarim2.test'] + $form)->assertCreated()->assertJson(['complete' => false, 'type' => 'warning']);
        $this->assertSame('failed', $json->json('mailboxes.0.status'));
        $this->assertNotEmpty($json->json('mailboxes.0.message'));
    }

    public function test_an_unreachable_mailcow_leaves_no_customer(): void
    {
        $this->mailcow->httpStatus = 500;
        $this->actingAs($this->opsUser())->postJson('/mail-customers', ['name' => 'X', 'domain' => 'x-musteri.test', 'mail_package_id' => $this->package->id])
            ->assertUnprocessable()->assertJsonValidationErrors('domain');
        $this->assertSame(0, Site::mailOnly()->withTrashed()->count());
    }

    // ── Customer page ───────────────────────────────────────────────────

    public function test_the_page_embeds_the_panel_with_the_rights_of_the_role(): void
    {
        $site = $this->customer();
        $panel = function (OpsRole $role) use ($site): array {
            $html = $this->actingAs($this->opsUser($role))->get('/mail-customers/'.$site->id)->assertOk()->assertSee(__('mail_customers.mail_only'))->getContent();
            preg_match('/data-mail-customer-panel="([^"]+)"/', $html, $match);

            return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
        };

        $options = $panel(OpsRole::SuperAdmin);
        $this->assertSame('/mail-customers/'.$site->id.'/api', $options['base']);
        $this->assertArrayNotHasKey('header', $options);
        $this->assertArrayNotHasKey('urls', $options);
        $this->assertSame(['manage' => true, 'remove' => true, 'passwordLink' => true, 'webmail' => true, 'domains' => true, 'migration' => true, 'billing' => false], $options['features']);
        $this->assertSame(['manage' => true, 'remove' => false, 'webmail' => false], array_intersect_key($panel(OpsRole::Operator)['features'], ['manage' => 1, 'remove' => 1, 'webmail' => 1]));
        $this->assertSame(['manage' => false, 'remove' => false, 'webmail' => false], array_intersect_key($panel(OpsRole::Viewer)['features'], ['manage' => 1, 'remove' => 1, 'webmail' => 1]));
        // Drawing the page reads nothing from mailcow.
        $this->assertSame([], $this->mailcow->paths('GET'));
    }

    public function test_the_package_is_saved_and_its_limits_applied(): void
    {
        Queue::fake([ApplyComailPackageJob::class]);
        $site = $this->customer();
        $big = MailPackage::query()->create(['name' => 'Büyük', 'slug' => 'buyuk', 'mailbox_limit' => 50, 'storage_mb' => 51200, 'mailbox_max_quota_mb' => 10240, 'alias_limit' => 50, 'currency' => 'TRY', 'is_active' => true]);

        $this->actingAs($this->opsUser(OpsRole::Operator))->postJson('/mail-customers/'.$site->id.'/package', ['mail_package_id' => ''])->assertJsonValidationErrors('mail_package_id');
        $this->postJson('/mail-customers/'.$site->id.'/package', ['mail_package_id' => $big->id])->assertOk();
        $this->assertSame((string) $big->id, (string) $site->fresh()->mail_package_id);
        $this->assertSame('buyuk', AuditLog::query()->where('action', 'comail.package_changed')->sole()->after['package']);
        Queue::assertPushed(ApplyComailPackageJob::class, 1);
    }

    public function test_closing_and_opening_switch_mailcow_and_delete_nothing(): void
    {
        $site = $this->customer();
        $this->comailDomain($site, 'ikinci.test', ['is_primary' => false]);
        $this->mailcow->addMailbox('info@musteri.test');
        $manager = $this->manager($site);
        $managers = app(MailManagers::class);
        $url = '/mail-customers/'.$site->id;
        $this->actingAs($this->opsUser());

        $this->postJson($url.'/archive')->assertUnprocessable()->assertJson(['error' => 'customer_open']);
        $this->postJson($url.'/close')->assertOk();
        $this->assertSame(SiteStatus::Stopped, $site->fresh()->status);
        foreach (['musteri.test', 'ikinci.test'] as $domain) {
            $this->assertSame(0, (int) $this->mailcow->domains[$domain]['active']);
        }
        $this->assertTrue($managers->usable($manager)->isEmpty());
        $this->assertSame([], array_filter($this->mailcow->paths('POST'), static fn (string $path): bool => str_contains($path, 'delete')));

        // The second domain has no mailbox: opening it would reject its mail for good.
        $this->postJson($url.'/open')->assertOk()->assertJson(['type' => 'warning']);
        $this->assertSame(SiteStatus::Active, $site->fresh()->status);
        $this->assertSame([1, 0], [(int) $this->mailcow->domains['musteri.test']['active'], (int) $this->mailcow->domains['ikinci.test']['active']]);
        $this->assertSame(MailCustomerState::MAIL_CLOSED, MailCustomerState::of($site->fresh()));
        $this->assertFalse($managers->usable($manager)->isEmpty());

        $this->postJson($url.'/open', ['domain' => 'ikinci.test'])->assertUnprocessable()->assertJson(['error' => 'domain_without_mailboxes']);
        $this->postJson($url.'/open', ['domain' => 'baska.test'])->assertJsonValidationErrors('domain');
    }

    public function test_a_failed_close_leaves_the_customer_open_and_says_so(): void
    {
        $site = $this->customer();
        $this->mailcow->failOn['/edit/domain'] = 'access_denied';
        $this->actingAs($this->opsUser())->postJson('/mail-customers/'.$site->id.'/close')->assertUnprocessable()->assertJson(['error' => 'close_failed']);
        $this->assertSame(SiteStatus::Active, $site->fresh()->status);
        $this->assertSame(['musteri.test'], AuditLog::query()->where('action', 'mail_customer.close_failed')->sole()->after['failed']);
    }

    public function test_an_archived_customer_can_only_be_restored_and_comes_back_closed(): void
    {
        $site = $this->customer();
        $this->mailcow->addMailbox('info@musteri.test');
        $url = '/mail-customers/'.$site->id;
        $this->actingAs($this->opsUser());
        $this->postJson($url.'/restore')->assertNotFound();
        $this->postJson($url.'/close')->assertOk();
        $this->postJson($url.'/archive')->assertOk();

        $this->assertSoftDeleted($site);
        $this->assertArrayHasKey('musteri.test', $this->mailcow->domains);
        $this->assertArrayHasKey('info@musteri.test', $this->mailcow->mailboxes);
        $this->get($url)->assertOk()->assertSee(__('mail_customers.show.restore'))->assertDontSee('data-mail-customer-panel', false);
        $this->getJson($url.'/api/overview')->assertNotFound();
        foreach (['/open', '/close', '/archive', '/package', '/domains', '/dns/check', '/managers'] as $path) {
            $this->postJson($url.$path)->assertNotFound();
        }
        $this->postJson('/mail-customers', ['name' => 'B', 'domain' => 'musteri.test', 'mail_package_id' => $this->package->id])->assertJsonValidationErrors('domain');

        $this->postJson($url.'/restore')->assertOk();
        $this->assertSame(MailCustomerState::CLOSED, MailCustomerState::of($site->fresh()));
    }

    public function test_a_second_domain_respects_the_package_and_other_owners(): void
    {
        $site = $this->customer();
        $this->comailSite('dolu.test');
        $url = '/mail-customers/'.$site->id.'/domains';
        $this->actingAs($this->opsUser(OpsRole::Operator));

        $this->postJson($url, ['domain' => 'dolu.test'])->assertUnprocessable()->assertJson(['error' => 'domain_taken']);
        $this->postJson($url, ['domain' => 'www.ikinci.test'])->assertUnprocessable();
        $this->mailcow->domains['ikinci.test'] = ['domain_name' => 'ikinci.test', 'active' => 0, 'active_int' => 0];
        $this->postJson($url, ['domain' => 'Ikinci.test'])->assertOk()->assertJson(['type' => 'warning']);
        $row = SiteComailDomain::query()->where('domain', 'ikinci.test')->sole();
        $this->assertSame([(string) $site->id, false, false], [(string) $row->site_id, (bool) $row->is_primary, $row->isMailcowActive()]);

        $this->package->forceFill(['domain_limit' => 2])->save();
        $this->postJson($url, ['domain' => 'ucuncu.test'])->assertUnprocessable()->assertJson(['error' => 'limit_domains']);

        $this->package->forceFill(['domain_limit' => null])->save();
        $this->mailcow->failOn['/add/domain'] = 'access_denied';
        $this->postJson($url, ['domain' => 'dorduncu.test'])->assertUnprocessable();
        $this->assertSame(2, $site->comailDomains()->count());
    }

    public function test_managers_are_invited_with_a_link_shown_once_and_revoked(): void
    {
        $site = $this->customer();
        $other = $this->customer('baska.test', 'Başka');
        $url = '/mail-customers/'.$site->id.'/managers';
        $this->actingAs($user = $this->opsUser(OpsRole::Operator));

        $this->postJson($url, ['email' => 'ali@musteri.test'])->assertUnprocessable()->assertJson(['error' => 'address_inside_customer']);
        $answer = $this->postJson($url, ['email' => 'ayse@example.com', 'name' => 'Ayşe'])->assertCreated()->assertJson(['ok' => true, 'mailed' => false]);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $first = basename($answer->json('once.manager_invite_url'));
        $second = basename($this->postJson($url, ['email' => 'ayse@example.com'])->assertCreated()->json('once.manager_invite_url'));
        $this->assertNull(app(MailManagers::class)->findInvite($first));
        $this->assertNotNull(app(MailManagers::class)->findInvite($second));

        $access = MailManagerAccess::query()->sole();
        $this->assertSame((string) $user->email, $access->invited_by);
        $this->get('/mail-customers/'.$site->id)->assertOk()->assertSee('ayse@example.com')->assertDontSee($second);
        $this->deleteJson('/mail-customers/'.$other->id.'/managers/'.$access->mail_manager_id)->assertNotFound();
        $this->deleteJson($url.'/'.$access->mail_manager_id)->assertOk();
        $this->assertSame(0, MailManagerAccess::query()->count());
        $this->assertSame(['mail_manager.invited', 'mail_manager.invited', 'mail_manager.revoked'], AuditLog::query()->where('subject_id', $site->id)->orderBy('id')->pluck('action')->all());
    }

    // ── Mail API for staff ──────────────────────────────────────────────

    public function test_the_api_checks_the_role_and_names_the_staff_member(): void
    {
        $site = $this->customer();
        $this->mailcow->addMailbox('info@musteri.test', 1024, 4096);
        $this->mailcow->addMailbox('eski@musteri.test');
        $api = '/mail-customers/'.$site->id.'/api';

        $this->getJson($api.'/overview')->assertUnauthorized();
        $this->actingAs($this->opsUser(OpsRole::Viewer));
        $this->getJson($api.'/overview')->assertOk()->assertJsonPath('domains.0.mail_active', true);
        $this->assertSame(2, (int) $site->fresh()->comail_mailbox_count);
        $this->getJson($api.'/mailboxes')->assertOk()->assertJsonCount(2, 'mailboxes');
        $this->patchJson($api.'/mailboxes/info@musteri.test', ['name' => 'X'])->assertForbidden();

        $this->actingAs($operator = $this->opsUser(OpsRole::Operator));
        $this->patchJson($api.'/mailboxes/info@musteri.test', ['name' => 'Bilgi'])->assertOk();
        $audit = AuditLog::query()->where('action', 'comail.mailbox_updated')->sole();
        $this->assertSame($operator->id, $audit->actor_user_id);
        $this->assertNotSame('cms', $audit->after['source']);
        $this->deleteJson($api.'/mailboxes/eski@musteri.test')->assertForbidden();
        $this->postJson($api.'/mailboxes/bulk', ['action' => 'delete', 'addresses' => ['eski@musteri.test']])->assertForbidden();
        $this->postJson($api.'/mailboxes/info@musteri.test/webmail-login')->assertForbidden();
        $this->postJson($api.'/billing/orders', [])->assertForbidden();
        $this->patchJson($api.'/mailboxes/info@baska.test', ['name' => 'X'])->assertNotFound();

        $this->actingAs($this->opsUser());
        $this->deleteJson($api.'/mailboxes/eski@musteri.test')->assertOk();
        $this->assertSame(1, (int) $site->fresh()->comail_mailbox_count);
    }

    // ── Palette and MCP ─────────────────────────────────────────────────

    public function test_the_palette_finds_the_page_and_the_customers(): void
    {
        $site = $this->customer();
        $groups = collect((new PaletteSearch($this->opsUser(OpsRole::Viewer)))->search('musteri'))->keyBy('key');
        $this->assertContains(route('ops.mail-customers.index'), array_column($groups['pages']['items'], 'url'));
        $this->assertSame([route('ops.mail-customers.show', $site)], array_column($groups['mail_customers']['items'], 'url'));
        $this->assertArrayNotHasKey('sites', $groups->all());
    }

    public function test_the_mcp_tools_work_on_customers_only(): void
    {
        $this->comailSite('site.test');
        $created = $this->tool('create_mail_customer', ['name' => 'Ajan', 'domain' => 'ajan.test', 'mail_package_id' => $this->package->slug, 'mailboxes' => [['local_part' => 'info']]]);
        $this->assertTrue($created['ok']);
        $this->assertTrue($created['complete']);
        $this->assertStringContainsString('/sifre/', $created['once']['password_links'][0]['url']);
        $site = Site::mailOnly()->sole();

        config(['app.url' => 'https://plane.example']);
        $list = $this->tool('list_mail_customers', ['q' => 'ajan']);
        $this->assertSame('https://plane.example/mail-customers/'.$site->id, $list['customers'][0]['url']);
        $this->assertSame(['ajan.test'], array_column($list['customers'], 'domain'));
        $this->assertContains($this->package->slug, array_column($list['packages'], 'slug'));
        $this->assertSame('open', $this->tool('get_mail_customer', ['customer' => 'ajan.test'])['customer']['state']);
        $this->assertStringContainsString('not_found', json_encode($this->tool('get_mail_customer', ['customer' => 'site.test'])));

        $packaged = $this->tool('set_mail_customer_package', ['customer' => $site->slug, 'mail_package_id' => $this->package->id]);
        $this->assertSame($this->package->slug, $packaged['customer']['package']['slug']);
        $this->assertArrayNotHasKey('site', $packaged);
        $this->assertStringContainsString('/davet/', $this->tool('invite_mail_manager', ['customer' => $site->id, 'email' => 'a@example.com'])['once']['manager_invite_url']);
        $this->assertSame('closed', $this->tool('close_mail_customer', ['customer' => $site->slug, 'confirmed' => true])['customer']['state']);
        $this->assertSame('open', $this->tool('open_mail_customer', ['customer' => $site->slug])['customer']['state']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function customer(string $domain = 'musteri.test', string $name = 'Müşteri AŞ', ?int $usage = null, bool $active = true): Site
    {
        $site = Site::factory()->mailOnly()->create(['name' => $name, 'primary_domain' => $domain, 'status' => SiteStatus::Active, 'mail_package_id' => $this->package->id]);
        $this->comailDomain($site, $domain, ['mailcow_active' => $active, 'dns_checked_at' => now(), 'dns_check' => ['records' => [['status' => 'ok']]]]);
        if ($usage !== null) {
            $site->forceFill(['comail_mailbox_count' => 1, 'comail_used_bytes' => (int) ($this->package->storage_mb * 1048576 * $usage / 100), 'comail_allocated_mb' => 1024, 'comail_usage_at' => now()])->save();
        }

        return $site;
    }

    private function manager(Site $site): MailManager
    {
        $managers = app(MailManagers::class);

        return $managers->accept(basename($managers->invite($site, 'ayse@example.com', 'Ayşe', 'ops')['url']), 'uzun-bir-sifre-1')->manager;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $this->token ??= McpToken::issue($this->opsUser(), 'agent', ['read', 'write', 'danger'])[1];
        $response = $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments],
        ])->assertOk();

        return json_decode((string) $response->json('result.content.0.text'), true) ?? [];
    }

    private ?string $token = null;
}
