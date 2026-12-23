<?php

namespace Tests\Feature\MailCustomers;

use App\Enums\SiteStatus;
use App\Models\AuditLog;
use App\Models\MailPackage;
use App\Models\MailPasswordLink;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailException;
use App\Services\MailCustomers\MailPasswordLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\TestCase;

/**
 * One-time links with which the user of a mailbox sets the password (plan Task 4).
 */
class MailPasswordLinkTest extends TestCase
{
    use ComailTestHelpers;
    use RefreshDatabase;

    private const HOST = 'https://posta.codron.co';

    private const REFUSED = 'Bu bağlantı artık kullanılamıyor';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComail();
        // Relative test urls (the signed CMS calls) stay on Plane's host after a visit to the customer host.
        URL::forceRootUrl('https://plane.example.test');
        $this->site = $this->comailSite();
        $this->comailDomain($this->site);
        $this->mailcow->addMailbox('info@acme.test', 1024);
        $this->mailcow->passwords['info@acme.test'] = 'old-password';
    }

    public function test_a_cms_site_gets_a_link_on_the_customer_host_and_only_the_hash_is_stored(): void
    {
        $this->travelTo(now()->startOfSecond());
        $response = $this->signed('POST', '/mailboxes/info@acme.test/password-link', $this->site)->assertCreated();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->assertSame(['ok', 'url', 'expires_at'], array_keys($response->json()));
        $this->assertMatchesRegularExpression('~\A'.self::HOST.'/sifre/[A-Za-z0-9]{40}\z~', $response->json('url'));
        $this->assertSame(now()->addDay()->toIso8601String(), $response->json('expires_at'));

        $token = basename($response->json('url'));
        $row = MailPasswordLink::query()->sole();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, (string) json_encode($row->getAttributes()));

        $audit = AuditLog::query()->where('action', 'comail.password_link_created')->sole();
        $this->assertSame('info@acme.test', $audit->after['address']);
        $this->assertStringNotContainsString($token, (string) json_encode($audit->getAttributes()));
    }

    public function test_opening_the_page_never_uses_the_link(): void
    {
        $url = $this->link();
        $this->mailcow->calls = [];
        foreach (range(1, 3) as $ignored) {
            $page = $this->get($url)->assertOk()->assertSee('info@acme.test')->assertSee('Şifreyi kaydet');
        }
        $this->call('HEAD', $url)->assertOk();
        $this->assertSame([], $this->mailcow->calls);

        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));
        $this->assertSame('nosniff', $page->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $page->headers->get('X-Robots-Tag'));
        $csp = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)|\son\w+=|\sstyle=/', (string) $page->getContent());
        $this->assertSame([], $page->headers->getCookies());

        $this->submit($url)->assertOk();
    }

    public function test_the_password_is_set_once_and_the_forced_change_is_cleared(): void
    {
        $this->mailcow->mailboxes['info@acme.test']['attributes']['force_pw_update'] = '1';
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $url = $this->link();

        $done = $this->submit($url, 'yepyeni-sifre-1')->assertOk()->assertSee('Şifreniz kaydedildi');
        $this->assertStringNotContainsString('yepyeni-sifre-1', (string) $done->getContent());
        $this->assertSame('yepyeni-sifre-1', $this->mailcow->passwords['info@acme.test']);
        $this->assertSame('0', $this->mailcow->mailboxes['info@acme.test']['attributes']['force_pw_update']);

        $this->submit($url, 'baska-bir-sifre')->assertGone()->assertSee(self::REFUSED);
        $this->get($url)->assertGone()->assertSee(self::REFUSED);
        $this->assertSame('yepyeni-sifre-1', $this->mailcow->passwords['info@acme.test']);

        $audit = AuditLog::query()->where('action', 'comail.password_link_used')->sole();
        $this->assertSame((string) $this->site->id, $audit->subject_id);
        foreach ([(string) json_encode($audit->getAttributes()), ...$logged] as $text) {
            $this->assertStringNotContainsString('yepyeni-sifre-1', $text);
            $this->assertStringNotContainsString(basename($url), $text);
        }
    }

    public function test_every_unusable_link_gets_the_same_page(): void
    {
        $unknown = $this->get(self::HOST.'/sifre/'.str_repeat('a', 40))->assertGone()->getContent();
        $this->assertSame($unknown, $this->get(self::HOST.'/sifre/short')->assertGone()->getContent());

        $old = $this->link();
        $new = $this->link();
        $this->assertSame($unknown, $this->submit($old)->assertGone()->getContent());
        $this->get($new)->assertOk();

        $this->travel(MailPasswordLinks::TTL_HOURS * 60 + 1)->minutes();
        $this->assertSame($unknown, $this->get($new)->assertGone()->getContent());
        $this->assertSame($unknown, $this->submit($new)->assertGone()->getContent());

        // Deleted by hand in mailcow: only the submit can notice.
        $gone = $this->link();
        unset($this->mailcow->mailboxes['info@acme.test']);
        $this->assertSame($unknown, $this->submit($gone)->assertGone()->getContent());
        $this->assertSame('old-password', $this->mailcow->passwords['info@acme.test']);
    }

    public function test_a_link_dies_with_its_domain_and_its_customer(): void
    {
        $url = $this->link();
        $other = $this->comailSite('other.test');
        SiteComailDomain::query()->where('domain', 'acme.test')->update(['site_id' => $other->id]);
        $this->submit($url)->assertGone();

        SiteComailDomain::query()->where('domain', 'acme.test')->update(['site_id' => $this->site->id]);
        $url = $this->link();
        $this->site->forceFill(['status' => SiteStatus::Archived])->save();
        $this->get($url)->assertGone();
        $this->submit($url)->assertGone();

        $this->site->forceFill(['status' => SiteStatus::Active])->save();
        $this->get($url)->assertOk();
        $this->site->delete();
        $this->submit($url)->assertGone();
        $this->assertSame('old-password', $this->mailcow->passwords['info@acme.test']);
    }

    public function test_a_closed_mail_customer_has_no_working_link(): void
    {
        $customer = Site::factory()->mailOnly()->create(['primary_domain' => 'mail.example', 'status' => SiteStatus::Active]);
        $this->comailDomain($customer, 'mail.example');
        $this->mailcow->addMailbox('a@mail.example', 512);
        $url = app(MailPasswordLinks::class)->create($customer, 'A@mail.example', 'test')['url'];
        $this->get($url)->assertOk();

        $customer->forceFill(['status' => SiteStatus::Stopped])->save();
        $this->submit($url)->assertGone();
        $this->assertRefused('not_found', fn () => app(MailPasswordLinks::class)->create($customer, 'a@mail.example', 'test'));
    }

    public function test_a_mailcow_failure_leaves_the_link_usable(): void
    {
        $url = $this->link();
        $this->mailcow->failOn['/edit/mailbox'] = ['type' => 'danger', 'log' => [], 'msg' => ['password_complexity']];
        $failed = $this->submit($url, 'ilk-deneme-1')->assertStatus(422)->assertSee('Şifre kaydedilemedi');
        $this->assertStringNotContainsString('ilk-deneme-1', (string) $failed->getContent());
        $this->assertSame('old-password', $this->mailcow->passwords['info@acme.test']);

        $this->mailcow->failOn = [];
        $this->submit($url, 'ikinci-deneme')->assertOk();
        $this->assertSame('ikinci-deneme', $this->mailcow->passwords['info@acme.test']);
    }

    public function test_the_password_rule_is_the_one_of_the_api(): void
    {
        $url = $this->link();
        $this->submit($url, '12345')->assertStatus(422)->assertSee('Parola en az 6 karakter olmalı.');
        $this->submit($url, str_repeat('a', 129))->assertStatus(422)->assertSee('en fazla 128');
        $this->post($url, ['password' => 'yeterince-uzun', 'password_confirmation' => 'baska-uzun-1'])->assertStatus(422)->assertSee('İki şifre aynı değil');
        $this->post($url, ['password' => ['a', 'b'], 'password_confirmation' => ['a', 'b']])->assertStatus(422);
        $this->submit($url, '123456')->assertOk();
    }

    public function test_foreign_and_missing_mailboxes_are_refused_with_an_error_code(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');
        $this->mailcow->addMailbox('info@other.test', 512);

        // The CMS reads a 404 without `error` as "this Plane does not know the endpoint".
        foreach (['info@other.test', 'yok@acme.test', 'not-an-address'] as $address) {
            $this->signed('POST', '/mailboxes/'.$address.'/password-link', $this->site)
                ->assertNotFound()->assertJsonPath('ok', false)->assertJsonPath('error', 'not_found');
        }
        $this->assertSame(0, MailPasswordLink::query()->count());
    }

    public function test_a_changed_deleted_or_new_mailbox_cancels_the_link(): void
    {
        $url = $this->link();
        $this->signed('PATCH', '/mailboxes/info@acme.test', $this->site, ['name' => 'Bilgi'])->assertOk();
        $this->get($url)->assertOk();
        $this->signed('PATCH', '/mailboxes/info@acme.test', $this->site, ['password' => 'elle-verilen'])->assertOk();
        $this->get($url)->assertGone();

        $url = $this->link();
        $this->signed('POST', '/mailboxes/bulk', $this->site, ['action' => 'password', 'passwords' => [['address' => 'info@acme.test', 'password' => 'toplu-sifre']]])->assertOk();
        $this->get($url)->assertGone();

        $url = $this->link();
        $this->signed('DELETE', '/mailboxes/info@acme.test', $this->site)->assertOk();
        $this->get($url)->assertGone();
    }

    public function test_creation_and_the_page_are_throttled(): void
    {
        foreach (range(1, 10) as $ignored) {
            $url = $this->link();
        }
        $this->signed('POST', '/mailboxes/info@acme.test/password-link', $this->site)
            ->assertStatus(429)->assertJsonPath('error', 'rate_limited');

        foreach (range(1, 20) as $ignored) {
            $this->submit($url, '1')->assertStatus(422);
        }
        $this->submit($url, 'uzun-bir-sifre')->assertStatus(429)->assertSee('Çok fazla deneme')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($url)->assertOk();
    }

    public function test_the_link_page_exists_only_on_the_customer_host(): void
    {
        $token = basename($this->link());
        $this->get('https://plane.example.test/sifre/'.$token)->assertNotFound();
        $this->post('https://plane.example.test/sifre/'.$token, ['password' => 'x'])->assertNotFound();
    }

    private function link(): string
    {
        return (string) $this->signed('POST', '/mailboxes/info@acme.test/password-link', $this->site)->assertCreated()->json('url');
    }

    private function submit(string $url, string $password = 'yeni-sifre-12'): TestResponse
    {
        return $this->post($url, ['password' => $password, 'password_confirmation' => $password]);
    }

    private function assertRefused(string $error, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a refusal.');
        } catch (ComailException $exception) {
            $this->assertSame($error, $exception->error);
        }
    }

    public function test_staff_actions_outside_the_cms_cancel_the_link_too(): void
    {
        $bulk = fn (array $data) => $this->actingAs($this->opsUser())
            ->post(route('ops.comail.mailboxes.bulk'), $data + ['mailbox_ids' => ['info@acme.test']])->assertRedirect();

        $url = $this->link();
        $bulk(['action' => 'deactivate']);
        $this->get($url)->assertOk();
        $bulk(['action' => 'password', 'password_mode' => 'same', 'password' => 'personel-sifresi']);
        $this->assertSame('personel-sifresi', $this->mailcow->passwords['info@acme.test']);
        $this->submit($url)->assertGone();
        $this->assertSame('personel-sifresi', $this->mailcow->passwords['info@acme.test']);

        // Deleted by staff, then created again by staff.
        $url = $this->link();
        $bulk(['action' => 'delete']);
        $this->assertSame(0, MailPasswordLink::query()->count());

        $this->mailcow->addMailbox('info@acme.test');
        $url = $this->link();
        unset($this->mailcow->mailboxes['info@acme.test']);
        $this->site->forceFill(['mail_package_id' => MailPackage::query()->where('slug', 'business')->value('id')])->save();
        $this->actingAs($this->opsUser())->postJson(route('ops.sites.comail.mailboxes.store', $this->site), ['local_part' => 'info'])->assertCreated();
        $this->submit($url)->assertGone();
    }
}
