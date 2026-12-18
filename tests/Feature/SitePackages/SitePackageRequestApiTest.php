<?php

namespace Tests\Feature\SitePackages;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Http\Middleware\LimitSitePackageBody;
use App\Models\AuditLog;
use App\Models\OpsNotification;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SitePackageRequest;
use App\Models\SitePackageRequestReceipt;
use App\Services\SitePackages\ReceiptFile;
use App\Services\SitePackages\SiteAgreementManager;
use App\Services\SitePackages\SitePackageRequestPlan;
use App\Services\SitePackages\SitePackageRequests;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class SitePackageRequestApiTest extends SitePackageRequestTestCase
{
    public function test_options_list_what_may_be_asked(): void
    {
        $site = $this->site();
        $this->agree($site, 'kurumsal', ['period' => 'yearly', 'discount_type' => 'percent', 'discount_value' => '10']);
        $this->prices();
        $this->eft();
        $this->package('e-ticaret')->update(['is_active' => false]);
        $this->addon('toplu-mail')->update(['is_active' => false]);
        $this->addon('otocore')->update(['is_internal' => true]);
        $this->addon('ek-sayfa')->update(['price_monthly' => '9.00', 'currency' => 'USD']);

        $answer = $this->cms('GET', '/options', $site)->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('current', ['slug' => 'kurumsal', 'name' => 'Kurumsal', 'period' => 'yearly'])
            ->assertJsonPath('currency', 'TRY')
            ->assertJsonPath('bank.bank_name', 'Örnek Bank')
            ->assertJsonPath('bank.iban', 'TR00 0000 0000 0000 0000 0000 00')
            ->assertJsonPath('open_request', null)
            ->assertJsonPath('last_request', null);

        $this->assertSame(['bank_name', 'account_holder', 'iban'], array_keys($answer->json('bank')));
        $packages = collect($answer->json('packages'))->keyBy('slug');
        $this->assertSame(['tek-sayfa', 'kurumsal', 'kurumsal-plus'], $packages->keys()->all());
        $this->assertSame('2000.00', $packages['kurumsal-plus']['price_monthly']);
        $this->assertNull($packages['tek-sayfa']['price_monthly']);
        $this->assertSame(50, $packages['kurumsal-plus']['limits']['pages']);
        $this->assertFalse($packages['kurumsal']['all_modules']);
        $this->assertContains('blog', $packages['kurumsal']['modules']);

        $addons = collect($answer->json('addons'))->keyBy('slug');
        $this->assertFalse($addons->has('otocore'));
        $this->assertFalse($addons->has('toplu-mail'));
        $this->assertSame('150.50', $addons['ek-dil']['price_monthly']);
        $this->assertSame(['languages' => 1], $addons['ek-dil']['limits']);
        // Another currency than the answer's: to be told, not a wrong amount.
        $this->assertNull($addons['ek-sayfa']['price_monthly']);
        $this->assertStringContainsString('"limits":{}', (string) $answer->getContent());
        // Terms between the customer and the owner stay in Plane.
        $this->assertStringNotContainsString('discount', (string) $answer->getContent());
    }

    public function test_a_package_with_every_module_says_so(): void
    {
        $this->package('kurumsal-plus')->update(['all_modules' => true]);

        $packages = collect($this->cms('GET', '/options', $this->site())->assertOk()->json('packages'))->keyBy('slug');

        $this->assertTrue($packages['kurumsal-plus']['all_modules']);
        $this->assertSame([], $packages['kurumsal-plus']['modules']);
        $this->assertFalse($packages['tek-sayfa']['all_modules']);
        $this->assertNotSame([], $packages['tek-sayfa']['modules']);
    }

    public function test_bank_is_null_until_eft_is_on_with_an_iban(): void
    {
        $site = $this->site();
        $this->cms('GET', '/options', $site)->assertOk()->assertJsonPath('bank', null)->assertJsonPath('current', null);

        $this->eft(enabled: false);
        $this->cms('GET', '/options', $site)->assertOk()->assertJsonPath('bank', null);
    }

    public function test_a_request_is_stored_as_asked_and_changes_nothing(): void
    {
        $site = $this->site();
        $this->agree($site);
        $this->prices();
        $revision = $site->agreement->revision;

        $answer = $this->cms('POST', '/requests', $site, $this->wish('kurumsal-plus', ['ek-dil' => 2], 'monthly', [
            'note' => ' Yeni diller gerekiyor ', 'contact_name' => 'Ayşe Örnek', 'contact_phone' => '0555 000 00 00',
        ]))->assertCreated()
            ->assertJsonPath('request.status', 'open')
            ->assertJsonPath('request.package', ['slug' => 'kurumsal-plus', 'name' => 'Kurumsal+'])
            ->assertJsonPath('request.addons', [['slug' => 'ek-dil', 'name' => 'Ek Dil', 'quantity' => 2]])
            ->assertJsonPath('request.total', '2301.00')
            ->assertJsonPath('request.currency', 'TRY')
            ->assertJsonPath('request.note', 'Yeni diller gerekiyor')
            ->assertJsonPath('request.has_receipt', false)
            ->assertJsonPath('request.decision_note', null);

        $this->assertMatchesRegularExpression('/\APK-[A-HJ-NP-Z2-9]{6}\z/', $answer->json('request.reference'));
        $this->assertSame('kurumsal', $site->agreement()->first()->package->slug);
        $this->assertSame($revision, $site->agreement()->first()->revision);
        $this->assertSame(1, AuditLog::query()->where('action', 'site.package_request.created')->where('subject_id', $site->id)->count());

        // The catalog changes; the request still reads as it was asked.
        $this->addon('ek-dil')->update(['name' => 'Başka Ad', 'price_monthly' => '999.00']);
        $this->cms('GET', '/options', $site)->assertOk()
            ->assertJsonPath('open_request.addons.0.name', 'Ek Dil')
            ->assertJsonPath('open_request.total', '2301.00');
    }

    public function test_a_missing_price_leaves_the_total_null(): void
    {
        $this->prices();
        $this->addon('ek-dil')->update(['price_monthly' => null]);

        $this->assertNull($this->ask($this->site(), 'kurumsal', ['ek-dil' => 1])->total);
    }

    public function test_different_currencies_leave_the_total_null(): void
    {
        $this->prices();
        $this->addon('ek-dil')->update(['currency' => 'USD']);

        $this->assertNull($this->ask($this->site(), 'kurumsal', ['ek-dil' => 1])->total);
    }

    public function test_one_waiting_request_per_site(): void
    {
        $site = $this->site();
        $first = $this->ask($site);

        $this->cms('POST', '/requests', $site, $this->wish('kurumsal'))->assertStatus(409)
            ->assertJsonPath('ok', false)->assertJsonPath('error', 'open_request_exists')->assertJsonPath('request.id', $first->id);
        $this->assertSame(1, SitePackageRequest::query()->count());

        // Another site is not affected; after a cancel the site may ask again.
        $this->ask($this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']));
        $this->cms('POST', '/requests/'.$first->id.'/cancel', $site)->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->ask($site);
    }

    public function test_the_database_refuses_a_second_waiting_request_when_two_arrive_at_once(): void
    {
        $site = $this->site();
        $rival = [
            'id' => '01k00000000000000000000123', 'reference' => 'PK-RACE22', 'site_id' => $site->id, 'open_site_id' => $site->id,
            'status' => 'open', 'period' => 'monthly', 'addons' => '[]', 'currency' => 'TRY', 'created_at' => now(), 'updated_at' => now(),
        ];
        // The other call commits between the check and the insert of this one. The test has one
        // connection, so the rival row goes with the rollback and is put back after it.
        SitePackageRequest::creating(function () use ($rival): void {
            DB::table('site_package_requests')->insert($rival);
            DB::afterRollBack(static fn () => DB::table('site_package_requests')->insert($rival));
        });

        $this->cms('POST', '/requests', $site, $this->wish('kurumsal'))->assertStatus(409)
            ->assertJsonPath('error', 'open_request_exists')->assertJsonPath('request.reference', 'PK-RACE22');
        $this->assertSame(1, SitePackageRequest::query()->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedWishes(): array
    {
        $base = ['package' => 'kurumsal', 'addons' => [], 'period' => 'monthly'];

        return [
            'nothing asked' => [['package' => null] + $base, 'validation_failed'],
            'period' => [['period' => 'weekly'] + $base, 'validation_failed'],
            'no period' => [['package' => 'kurumsal'], 'validation_failed'],
            'quantity zero' => [['addons' => [['slug' => 'ek-dil', 'quantity' => 0]]] + $base, 'validation_failed'],
            'quantity text' => [['addons' => [['slug' => 'ek-dil', 'quantity' => '2']]] + $base, 'validation_failed'],
            'quantity huge' => [['addons' => [['slug' => 'ek-dil', 'quantity' => 10001]]] + $base, 'validation_failed'],
            'same add-on twice' => [['addons' => [['slug' => 'ek-dil', 'quantity' => 1], ['slug' => 'ek-dil', 'quantity' => 1]]] + $base, 'validation_failed'],
            'addons shape' => [['addons' => 'ek-dil'] + $base, 'validation_failed'],
            'note too long' => [['note' => str_repeat('a', 1001)] + $base, 'validation_failed'],
            'note shape' => [['note' => ['a']] + $base, 'validation_failed'],
            'internal package' => [['package' => 'gelistirici'] + $base, 'package_unavailable'],
            'inactive package' => [['package' => 'tek-sayfa'] + $base, 'package_unavailable'],
            'unknown package' => [['package' => 'yok'] + $base, 'package_unavailable'],
            'internal add-on' => [['addons' => [['slug' => 'otocore', 'quantity' => 1]]] + $base, 'addon_unavailable'],
            'inactive add-on' => [['addons' => [['slug' => 'toplu-mail', 'quantity' => 1]]] + $base, 'addon_unavailable'],
            'add-on without a package' => [['package' => null, 'addons' => [['slug' => 'ek-dil', 'quantity' => 1]]] + $base, 'package_required'],
        ];
    }

    /**
     * @param  array<string, mixed>  $wish
     */
    #[DataProvider('refusedWishes')]
    public function test_a_wrong_wish_is_refused(array $wish, string $error): void
    {
        $this->package('tek-sayfa')->update(['is_active' => false]);
        $this->addon('toplu-mail')->update(['is_active' => false]);
        $this->addon('otocore')->update(['is_internal' => true]);

        $answer = $this->cms('POST', '/requests', $this->site(), $wish)->assertStatus(422)->assertJsonPath('ok', false)->assertJsonPath('error', $error);
        $this->assertNotSame('', (string) $answer->json('message'));
        $this->assertSame(0, SitePackageRequest::query()->count());
    }

    public function test_a_broken_body_and_an_oversized_body_are_refused(): void
    {
        $site = $this->site();
        $this->cms('POST', '/requests', $site, '{')->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->cms('POST', '/requests', $site, str_repeat('x', LimitSitePackageBody::OTHER_BYTES + 1))->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    }

    public function test_every_call_needs_the_signature_of_the_site(): void
    {
        $site = $this->site();
        $request = $this->ask($site);

        foreach ([['GET', '/options'], ['POST', '/requests'], ['POST', '/requests/'.$request->id.'/receipt'], ['POST', '/requests/'.$request->id.'/cancel']] as [$method, $uri]) {
            $this->cms($method, $uri, $site, null, 'another-secret')->assertUnauthorized();
            $this->json($method, '/internal/site/v1/package'.$uri)->assertUnauthorized();
        }
        $this->assertTrue($request->refresh()->isWaiting());
    }

    public function test_quotas_are_per_site_and_lower_for_receipts(): void
    {
        $site = $this->site();
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $request = $this->ask($site);

        for ($i = 0; $i < 10; $i++) {
            $this->sendReceipt($site, $request->id, $this->pdf())->assertOk();
        }
        $this->sendReceipt($site, $request->id, $this->pdf())->assertStatus(429)->assertJsonPath('error', 'rate_limited');

        for ($i = 0; $i < 60; $i++) {
            $last = $this->cms('GET', '/options', $site);
        }
        $last->assertStatus(429)->assertJsonPath('ok', false)->assertJsonPath('error', 'rate_limited');
        $this->cms('GET', '/options', $other)->assertOk();

        config()->set('ops.entitlements.site_api_ip_per_minute', 1);
        $this->cms('GET', '/options', $other)->assertStatus(429);
    }

    public function test_a_loop_of_requests_ends_for_the_day(): void
    {
        $site = $this->site();
        for ($i = 0; $i < 20; $i++) {
            $this->cms('POST', '/requests/'.$this->ask($site)->id.'/cancel', $site)->assertOk();
        }

        $this->cms('POST', '/requests', $site, $this->wish())->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->travel(2)->days();
        $this->ask($site);
    }

    public function test_another_sites_request_does_not_exist(): void
    {
        $site = $this->site();
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $request = $this->ask($site);

        foreach ([$request->id, '01k00000000000000000000000', 'x'] as $id) {
            $this->cms('POST', '/requests/'.$id.'/cancel', $other)->assertNotFound()->assertJsonPath('error', 'not_found');
            $this->sendReceipt($other, $id, $this->pdf())->assertNotFound()->assertJsonPath('error', 'not_found');
        }
        $this->cms('GET', '/options', $other)->assertOk()->assertJsonPath('open_request', null)->assertJsonPath('last_request', null);
        $this->assertSame('open', $request->refresh()->status);
        $this->assertFalse($request->hasReceipt());
    }

    public function test_the_last_decided_request_is_shown_next_to_the_waiting_one(): void
    {
        $site = $this->site();
        $old = $this->ask($site);
        $this->cms('POST', '/requests/'.$old->id.'/cancel', $site)->assertOk();
        $this->travel(5)->minutes();
        $declined = $this->ask($site);
        $declined->forceFill(['status' => 'declined', 'open_site_id' => null, 'decision_note' => 'Önce ödeme gerekiyor.', 'decided_at' => now()])->save();

        $this->cms('GET', '/options', $site)->assertOk()
            ->assertJsonPath('open_request', null)
            ->assertJsonPath('last_request.id', $declined->id)
            ->assertJsonPath('last_request.status', 'declined')
            ->assertJsonPath('last_request.decision_note', 'Önce ödeme gerekiyor.');

        $open = $this->ask($site);
        $this->cms('GET', '/options', $site)->assertOk()
            ->assertJsonPath('open_request.id', $open->id)
            ->assertJsonPath('last_request.id', $declined->id);

        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $this->cms('GET', '/options', $other)->assertOk()->assertJsonPath('last_request', null);
    }

    public function test_a_receipt_is_kept_in_the_database_and_a_new_one_replaces_it(): void
    {
        $site = $this->site();
        $request = $this->ask($site);

        $this->sendReceipt($site, $request->id, $this->pdf('bir'), '../../etc/havale.php')->assertOk()
            ->assertJsonPath('request.status', 'receipt_sent')->assertJsonPath('request.has_receipt', true)
            ->assertJsonMissing(['content_base64' => base64_encode($this->pdf('bir'))]);
        $this->assertSame('havale.pdf', $request->refresh()->receipt_name);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $this->sendReceipt($site, $request->id, $png, 'foto.jpeg', 'image/jpeg')->assertOk();

        $request->refresh();
        $this->assertSame('image/png', $request->receipt_mime);
        $this->assertSame('foto.png', $request->receipt_name);
        $this->assertSame(hash('sha256', $png), $request->receipt_sha256);
        $this->assertSame(1, SitePackageRequestReceipt::query()->count());
        $this->assertSame($png, base64_decode($request->receipt->content, true));
        $this->assertArrayNotHasKey('content', $request->receipt->toArray());
        $this->assertSame(2, AuditLog::query()->where('action', 'site.package_request.receipt')->count());
    }

    public function test_the_same_receipt_again_changes_nothing(): void
    {
        $this->mailReady();
        $site = $this->site();
        $request = $this->ask($site);
        $this->sendReceipt($site, $request->id, $this->pdf())->assertOk();
        $before = $request->refresh()->getAttributes();

        $this->travel(2)->hours();
        $this->sendReceipt($site, $request->id, $this->pdf(), 'baska-ad.pdf')->assertOk()->assertJsonPath('request.status', 'receipt_sent');

        $this->assertSame($before, $request->refresh()->getAttributes());
        $this->assertSame(1, AuditLog::query()->where('action', 'site.package_request.receipt')->count());
        $this->assertSame(1, OpsNotification::query()->where('notification_key', 'package_request_receipt')->count());
    }

    public function test_a_site_sends_ten_receipts_a_day_over_all_its_requests(): void
    {
        $site = $this->site();
        $other = $this->site(['slug' => 'other', 'primary_domain' => 'other.example.test']);
        $request = $this->ask($site);
        for ($i = 0; $i < 10; $i++) {
            if ($i === 5) {
                // A new request does not start the count again.
                $this->cms('POST', '/requests/'.$request->id.'/cancel', $site)->assertOk();
                $request = $this->ask($site);
                $this->travel(2)->minutes();
            }
            $this->sendReceipt($site, $request->id, $this->pdf((string) $i))->assertOk();
        }
        $this->travel(2)->minutes();

        $this->sendReceipt($site, $request->id, $this->pdf('11'))->assertStatus(429)->assertJsonPath('error', 'rate_limited');
        $this->assertSame($this->pdf('9'), base64_decode($request->receipt()->sole()->content, true));
        // The stored one again is still fine, and another site has its own count.
        $this->sendReceipt($site, $request->id, $this->pdf('9'))->assertOk();
        $this->sendReceipt($other, $this->ask($other)->id, $this->pdf())->assertOk();

        $this->travel(25)->hours();
        $this->sendReceipt($site, $request->id, $this->pdf('11'))->assertOk();
    }

    public function test_a_cancel_deletes_the_receipt_and_a_decision_keeps_it(): void
    {
        $site = $this->site();
        $cancelled = $this->ask($site);
        $this->sendReceipt($site, $cancelled->id, $this->pdf())->assertOk();
        $this->cms('POST', '/requests/'.$cancelled->id.'/cancel', $site)->assertOk()->assertJsonPath('request.has_receipt', false);

        $this->assertSame(0, SitePackageRequestReceipt::query()->count());
        $this->assertNull($cancelled->refresh()->receipt_name);
        $this->assertTrue(AuditLog::query()->where('action', 'site.package_request.cancelled')->sole()->after['receipt_deleted']);

        $admin = $this->user(OpsRole::SuperAdmin);
        foreach (['declined', 'approved'] as $decision) {
            $request = $this->ask($site);
            $this->sendReceipt($site, $request->id, $this->pdf($decision))->assertOk();
            $decision === 'declined'
                ? app(SitePackageRequests::class)->decline($request, 'Ödeme eksik', $admin, null)
                : app(SiteAgreementManager::class)->applyRequest($request, SitePackageRequestPlan::for($request->fresh())->token(), $admin, null);
            $this->assertSame($decision, $request->fresh()->status);
            $this->assertSame($this->pdf($decision), base64_decode($request->receipt()->sole()->content, true));
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function falseReceipts(): array
    {
        return [
            'html called pdf' => ['<!DOCTYPE html><html><script>alert(1)</script></html>', 'receipt_type'],
            'html with the pdf mark inside' => ["<html>\n%PDF-1.4\n</html>", 'receipt_type'],
            'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'receipt_type'],
            'gif' => ["GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'receipt_type'],
            'png mark only' => ["\x89PNG\r\n\x1a\nnope", 'receipt_type'],
            'program' => ["MZ\x90\x00\x03", 'receipt_type'],
            'text' => ['dekont', 'receipt_type'],
            'empty' => ['', 'receipt_invalid'],
        ];
    }

    #[DataProvider('falseReceipts')]
    public function test_the_type_of_a_receipt_comes_from_its_content(string $bytes, string $error): void
    {
        $site = $this->site();
        $request = $this->ask($site);

        $this->sendReceipt($site, $request->id, $bytes)->assertStatus(422)->assertJsonPath('error', $error);
        $this->assertSame('open', $request->refresh()->status);
        $this->assertSame(0, SitePackageRequestReceipt::query()->count());
    }

    public function test_a_receipt_is_at_most_five_megabytes(): void
    {
        $site = $this->site();
        $request = $this->ask($site);
        $fits = str_pad($this->pdf(), ReceiptFile::MAX_BYTES, "\n");

        $this->sendReceipt($site, $request->id, $fits)->assertOk();
        $this->assertSame(ReceiptFile::MAX_BYTES, $request->refresh()->receipt_size);
        $this->sendReceipt($site, $request->id, $fits."\n")->assertStatus(422)->assertJsonPath('error', 'receipt_too_large');
        $this->cms('POST', '/requests/'.$request->id.'/receipt', $site, str_repeat('x', LimitSitePackageBody::RECEIPT_BYTES + 1))
            ->assertStatus(422)->assertJsonPath('error', 'receipt_too_large');
        $this->cms('POST', '/requests/'.$request->id.'/receipt', $site, ['filename' => 'a.pdf', 'mime' => 'application/pdf', 'content_base64' => '%%%'])
            ->assertStatus(422)->assertJsonPath('error', 'receipt_invalid');
    }

    public function test_a_decided_request_takes_no_receipt_and_no_cancel(): void
    {
        $site = $this->site();
        $request = $this->ask($site);
        $request->forceFill(['status' => 'declined', 'open_site_id' => null, 'decided_at' => now()])->save();

        $this->sendReceipt($site, $request->id, $this->pdf())->assertStatus(409)->assertJsonPath('error', 'request_closed')->assertJsonPath('request.status', 'declined');
        $this->cms('POST', '/requests/'.$request->id.'/cancel', $site)->assertStatus(409)->assertJsonPath('error', 'request_closed');

        $second = $this->ask($site);
        $this->cms('POST', '/requests/'.$second->id.'/cancel', $site)->assertOk();
        // The CMS repeats a call whose answer it lost.
        $this->cms('POST', '/requests/'.$second->id.'/cancel', $site)->assertOk()->assertJsonPath('request.status', 'cancelled');
        $this->assertSame(1, AuditLog::query()->where('action', 'site.package_request.cancelled')->count());
    }

    public function test_the_operators_get_a_mail_without_contact_receipt_or_flood(): void
    {
        $this->mailReady();
        $this->prices();
        $site = $this->site();
        $request = $this->ask($site, 'kurumsal-plus', ['ek-dil' => 1], 'monthly', ['note' => 'gizli not', 'contact_phone' => '0555 000 00 00']);

        $mail = OpsNotification::query()->sole();
        $this->assertSame('package_request_new', $mail->notification_key);
        $this->assertSame('ops@example.test', $mail->recipient);
        $this->assertStringContainsString($request->reference, $mail->subject);
        $this->assertStringContainsString(route('ops.site-package-requests.show', $request), $mail->body);
        $this->assertStringNotContainsString('gizli not', $mail->body);
        $this->assertStringNotContainsString('0555', $mail->body);

        for ($i = 0; $i < 3; $i++) {
            $this->sendReceipt($site, $request->id, $this->pdf((string) $i))->assertOk();
        }
        $this->assertSame(1, OpsNotification::query()->where('notification_key', 'package_request_receipt')->count());

        for ($i = 0; $i < 8; $i++) {
            $this->cms('POST', '/requests/'.($i === 0 ? $request->id : SitePackageRequest::query()->waiting()->sole()->id).'/cancel', $site)->assertOk();
            $this->ask($site);
        }
        $this->assertSame(5, OpsNotification::query()->where('notification_key', 'package_request_new')->count());
    }

    public function test_a_site_without_a_secret_or_a_deleted_site_is_refused(): void
    {
        $site = $this->site(['status' => SiteStatus::Active]);
        $secret = (string) $site->agent_secret_encrypted;
        $site->delete();

        $this->cms('GET', '/options', $site, null, $secret)->assertUnauthorized();
        $this->assertSame(0, Site::query()->count());
        $this->assertSame(0, SiteAgreement::query()->count());
    }
}
