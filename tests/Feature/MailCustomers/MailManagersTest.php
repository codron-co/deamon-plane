<?php

namespace Tests\Feature\MailCustomers;

use App\Enums\SiteStatus;
use App\Jobs\SendMailManagerInviteJob;
use App\Jobs\SendMailManagerResetJob;
use App\Mail\MailManagerMail;
use App\Models\AuditLog;
use App\Models\MailManager;
use App\Models\MailManagerAccess;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailException;
use App\Services\MailCustomers\MailManagers;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Invitations, passwords and resets of the people on the customer host (plan Task 5).
 */
class MailManagersTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'uzun-bir-sifre-1';

    private MailManagers $managers;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->managers = app(MailManagers::class);
        $this->site = $this->customer('ceyizyolu.test');
    }

    public function test_an_invitation_is_stored_hashed_and_accepted_once(): void
    {
        $invite = $this->managers->invite($this->site, ' Ayse@Example.com ', 'Ayşe', 'ops@codron.co');
        $token = basename($invite['url']);
        $this->assertStringStartsWith('https://posta.codron.co/davet/', $invite['url']);
        $this->assertSame('ayse@example.com', $invite['manager']->email);
        $this->assertFalse($invite['mailed']);

        $access = MailManagerAccess::query()->sole();
        $this->assertSame(hash('sha256', $token), $access->invite_token_hash);
        $this->assertSame(MailManagerAccess::STATUS_INVITED, $access->status());
        $this->assertTrue($access->invite_expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)));
        $this->assertTrue($this->managers->usable($invite['manager'])->isEmpty());

        $this->assertRefused('validation_failed', fn () => $this->managers->accept($token, 'onbir-hane1'));
        $this->assertRefused('validation_failed', fn () => $this->managers->accept($token, str_repeat('ş', 40)));
        $this->managers->accept($token, self::PASSWORD);
        $this->assertRefused('link_invalid', fn () => $this->managers->accept($token, self::PASSWORD));

        $manager = MailManager::query()->sole();
        $this->assertNotSame(self::PASSWORD, $manager->password);
        $this->assertArrayNotHasKey('password', $manager->toArray());
        $this->assertTrue($this->managers->authenticate('AYSE@example.com', self::PASSWORD)?->is($manager));

        $this->assertSame(['mail_manager.invited', 'mail_manager.accepted'], AuditLog::query()->orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsString($token, AuditLog::query()->get()->toJson());
    }

    public function test_an_invitation_expires_and_a_new_one_cancels_it(): void
    {
        $first = basename($this->invite());
        $second = basename($this->invite());
        $this->assertNull($this->managers->findInvite($first));
        $this->assertNotNull($this->managers->findInvite($second));

        $this->travel(7 * 24 * 60 + 1)->minutes();
        $this->assertNull($this->managers->findInvite($second));
        $this->assertRefused('link_invalid', fn () => $this->managers->accept($second, self::PASSWORD));
        $this->assertSame(MailManagerAccess::STATUS_INVITE_EXPIRED, MailManagerAccess::query()->sole()->status());
    }

    public function test_an_address_on_any_domain_of_the_customer_is_refused(): void
    {
        SiteComailDomain::query()->create(['site_id' => $this->site->id, 'domain' => 'ikinci.test', 'is_primary' => false, 'status' => SiteComailDomain::STATUS_PENDING]);
        foreach (['ali@ceyizyolu.test', 'ALI@Ikinci.test'] as $email) {
            $this->assertRefused('address_inside_customer', fn () => $this->managers->invite($this->site, $email, null, 'ops'));
        }
        $this->assertRefused('validation_failed', fn () => $this->managers->invite($this->site, 'not an address', null, 'ops'));
        $this->assertSame(0, MailManager::query()->count());
    }

    public function test_only_open_mail_customers_have_managers(): void
    {
        $cms = Site::factory()->create(['status' => SiteStatus::Active]);
        $this->assertRefused('customer_closed', fn () => $this->managers->invite($cms, 'a@example.com', null, 'ops'));

        $url = $this->invite();
        $this->site->forceFill(['status' => SiteStatus::Stopped])->save();
        $this->assertRefused('customer_closed', fn () => $this->invite());
        $this->assertNull($this->managers->findInvite(basename($url)));
    }

    public function test_one_person_has_one_password_for_several_customers(): void
    {
        $manager = $this->accepted($this->site);
        $second = $this->customer('ikinci-musteri.test');
        $token = basename($this->managers->invite($second, 'ayse@example.com', 'Başka Ad', 'ops')['url']);

        // The second invitation cannot replace the password.
        $this->assertRefused('wrong_password', fn () => $this->managers->accept($token, 'saldirganin-sifresi'));
        $this->assertNull($this->managers->authenticate('ayse@example.com', 'saldirganin-sifresi'));
        $this->managers->accept($token, self::PASSWORD);

        $this->assertSame(1, MailManager::query()->count());
        $this->assertSame('Ayşe', $manager->fresh()->name);
        $this->assertCount(2, $this->managers->usable($manager));
        $this->assertRefused('already_manager', fn () => $this->managers->invite($second, 'ayse@example.com', null, 'ops'));

        $this->managers->revoke($second, $manager, 'ops');
        $this->assertSame([(string) $this->site->id], $this->managers->usable($manager)->pluck('site_id')->all());
    }

    public function test_nobody_signs_in_without_an_open_customer(): void
    {
        $manager = $this->accepted($this->site);
        $this->assertNull($this->managers->authenticate('ayse@example.com', 'yanlis-bir-sifre'));
        $this->assertNull($this->managers->authenticate('kimse@example.com', self::PASSWORD));

        $manager->forceFill(['disabled_at' => now()])->save();
        $this->assertNull($this->managers->authenticate('ayse@example.com', self::PASSWORD));
        $manager->forceFill(['disabled_at' => null])->save();
        $this->site->delete();
        $this->assertNull($this->managers->authenticate('ayse@example.com', self::PASSWORD));
        $this->site->restore();
        $this->managers->revoke($this->site, $manager, 'ops');
        $this->assertNull($this->managers->authenticate('ayse@example.com', self::PASSWORD));
    }

    public function test_the_reset_link_works_once_for_an_hour(): void
    {
        $manager = $this->accepted($this->site);
        $this->assertNull($this->managers->createReset('kimse@example.com'));
        $old = basename((string) $this->managers->createReset('ayse@example.com')['url']);
        $token = basename((string) $this->managers->createReset('ayse@example.com')['url']);
        $this->assertNull($this->managers->findReset($old));

        $stamp = $manager->fresh()->sessionStamp();
        $this->assertRefused('validation_failed', fn () => $this->managers->resetPassword($token, 'kisa'));
        $this->managers->resetPassword($token, 'yepyeni-uzun-sifre');
        $this->assertNotSame($stamp, $manager->fresh()->sessionStamp());
        $this->assertNull($this->managers->authenticate('ayse@example.com', self::PASSWORD));
        $this->assertNotNull($this->managers->authenticate('ayse@example.com', 'yepyeni-uzun-sifre'));
        $this->assertRefused('link_invalid', fn () => $this->managers->resetPassword($token, 'yepyeni-uzun-sifre'));

        $late = basename((string) $this->managers->createReset('ayse@example.com')['url']);
        $this->travel(61)->minutes();
        $this->assertRefused('link_invalid', fn () => $this->managers->resetPassword($late, 'yepyeni-uzun-sifre'));
    }

    public function test_the_mails_go_over_platform_mail_without_leaking_the_link(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->accepted($this->site);
        Mail::fake();

        SendMailManagerResetJob::dispatchSync('ayse@example.com');
        Mail::assertNothingSent();

        $settings = PlatformMailSetting::current();
        $settings->forceFill(['host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl', 'username' => 'u', 'password' => 'p', 'from_address' => 'noreply@codron.co', 'from_name' => 'CodRon', 'enabled' => true])->save();
        $this->assertTrue(PlatformMailSetting::current()->isReady());

        SendMailManagerResetJob::dispatchSync('kimse@example.com');
        Mail::assertNothingSent();

        $invite = $this->managers->invite($this->customer('uc.test'), 'veli@example.com', 'Veli', 'ops');
        $this->assertTrue($invite['mailed']);
        SendMailManagerResetJob::dispatchSync('ayse@example.com');

        Mail::assertSent(MailManagerMail::class, 2);
        Mail::assertSent(MailManagerMail::class, function (MailManagerMail $mail) use ($invite): bool {
            if (! $mail->hasTo('veli@example.com')) {
                return false;
            }
            $html = $mail->render();
            $this->assertStringContainsString($invite['url'], $html);
            $this->assertStringContainsString('Merhaba Veli,', $html);
            $this->assertStringContainsString('noreply@codron.co', (string) $mail->envelope()->from?->address);

            return true;
        });
        $this->assertStringNotContainsString(basename($invite['url']), implode("\n", $logged));

        $payload = serialize(new SendMailManagerInviteJob('a@example.com', null, 'x', 'https://posta.codron.co/davet/abc'));
        $this->assertNotEmpty($payload);
        $this->assertInstanceOf(ShouldBeEncrypted::class, new SendMailManagerResetJob('a@example.com'));
        $this->assertInstanceOf(ShouldBeEncrypted::class, unserialize($payload));
    }

    private function customer(string $domain): Site
    {
        return Site::factory()->mailOnly()->create(['primary_domain' => $domain]);
    }

    private function invite(): string
    {
        return $this->managers->invite($this->site, 'ayse@example.com', 'Ayşe', 'ops')['url'];
    }

    private function accepted(Site $site): MailManager
    {
        return $this->managers->accept(basename($this->managers->invite($site, 'ayse@example.com', 'Ayşe', 'ops')['url']), self::PASSWORD)->manager;
    }

    private function assertRefused(string $error, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a refusal: '.$error);
        } catch (ComailException $exception) {
            $this->assertSame($error, $exception->error);
        }
    }

    public function test_somebody_revoked_and_invited_again_can_recover_a_forgotten_password(): void
    {
        $person = $this->managers->accept(basename($this->managers->invite($this->site, 'ayse@example.com', null, 'ops')['url']), self::PASSWORD)->manager;
        $this->managers->revoke($this->site, $person, 'ops');
        $this->assertNull($this->managers->createReset('ayse@example.com'));

        $invite = basename($this->managers->invite($this->site, 'ayse@example.com', null, 'ops')['url']);
        $reset = $this->managers->createReset('ayse@example.com');
        $this->assertNotNull($reset);
        $this->managers->resetPassword(basename($reset['url']), 'yepyeni-uzun-sifre');

        // The invitation still has to be accepted, with the new password.
        $this->assertNull($this->managers->authenticate('ayse@example.com', 'yepyeni-uzun-sifre'));
        $this->assertRefused('wrong_password', fn () => $this->managers->accept($invite, self::PASSWORD));
        $this->managers->accept($invite, 'yepyeni-uzun-sifre');
        $this->assertNotNull($this->managers->authenticate('ayse@example.com', 'yepyeni-uzun-sifre'));
    }

    public function test_a_pending_invitation_recovers_nothing_when_it_expired_or_somebody_is_closed(): void
    {
        $person = $this->managers->accept(basename($this->managers->invite($this->site, 'ayse@example.com', null, 'ops')['url']), self::PASSWORD)->manager;
        $this->managers->revoke($this->site, $person, 'ops');
        $this->managers->invite($this->site, 'ayse@example.com', null, 'ops');

        $person->forceFill(['disabled_at' => now()])->save();
        $this->assertNull($this->managers->createReset('ayse@example.com'));
        $person->forceFill(['disabled_at' => null])->save();
        $this->site->forceFill(['status' => SiteStatus::Stopped])->save();
        $this->assertNull($this->managers->createReset('ayse@example.com'));
        $this->site->forceFill(['status' => SiteStatus::Active])->save();
        $this->assertNotNull($this->managers->createReset('ayse@example.com'));
        $this->travel(8)->days();
        $this->assertNull($this->managers->createReset('ayse@example.com'));
    }
}
