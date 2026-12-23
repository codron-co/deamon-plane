<?php

namespace Tests\Feature\MailCustomers;

use App\Models\MailManager;
use App\Models\Site;
use App\Models\SiteComailDomain;
use App\Services\Comail\ComailException;
use App\Services\Comail\MailboxPasswordCheck;
use App\Services\MailCustomers\MailboxLoginBudget;
use App\Services\MailCustomers\MailManagers;
use App\Services\MailCustomers\MailPasswordLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\Feature\MailCustomers\Support\PortalBrowser;
use Tests\TestCase;

/**
 * A manager whose address is a mailbox here signs in with the mailbox's password.
 */
class MailboxLoginTest extends TestCase
{
    use ComailTestHelpers;
    use PortalBrowser;
    use RefreshDatabase;

    private const INFO = 'info@ceyiz.test';

    private Site $site;

    /** @var MailboxPasswordCheck&object{passwords: array<string, string>, asked: list<string>, down: bool} */
    private MailboxPasswordCheck $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpComail();
        $this->setUpBrowser();
        $this->server = new class extends MailboxPasswordCheck
        {
            /** @var array<string, string> */
            public array $passwords = ['info@ceyiz.test' => 'kutu-sifresi-1'];

            /** @var list<string> */
            public array $asked = [];

            public bool $down = false;

            public function matches(string $address, string $password): bool
            {
                $this->asked[] = $address;

                return $this->down ? throw self::unavailable() : ($this->passwords[$address] ?? null) === $password;
            }
        };
        $this->app->instance(MailboxPasswordCheck::class, $this->server);

        $this->site = Site::factory()->mailOnly()->create(['name' => 'Çeyiz', 'primary_domain' => 'ceyiz.test']);
        $this->comailDomain($this->site, 'ceyiz.test', ['mailcow_active' => true]);
        $this->mailcow->addMailbox(self::INFO);
    }

    public function test_the_invitation_is_accepted_with_the_mailbox_password_and_plane_keeps_none(): void
    {
        $url = $this->invite();
        $this->browse('GET', $url)->assertOk()->assertSee('E-posta şifreniz')->assertDontSee('password_confirmation')->assertDontSee('Şifreyi kaydet');
        $this->browse('POST', $url, ['password' => 'yanlis'])->assertStatus(422)->assertSee('Şifre yanlış');
        $this->browse('POST', $url, ['password' => 'kutu-sifresi-1'])->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk()->assertSee('Çeyiz');
        $this->assertNull(MailManager::query()->sole()->password);
    }

    public function test_the_mailbox_password_of_today_signs_in_wherever_it_was_changed(): void
    {
        $this->accepted();
        $this->signInTo(' INFO@Ceyiz.test ', 'kutu-sifresi-1')->assertRedirect('/kutular');
        $this->server->passwords[self::INFO] = 'webmailden-yeni';
        $this->jar = [];
        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertStatus(422)->assertSee('şifre yanlış');
        $this->signInTo(self::INFO, 'webmailden-yeni')->assertRedirect('/kutular');
    }

    public function test_an_older_password_of_plane_no_longer_counts_and_is_erased(): void
    {
        $this->accepted();
        MailManager::query()->update(['password' => Hash::make(self::PASSWORD)]);
        $this->signInTo(self::INFO, self::PASSWORD)->assertStatus(422);
        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertRedirect('/kutular');
        $this->assertNull(MailManager::query()->sole()->password);
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
    }

    public function test_an_address_elsewhere_keeps_its_own_password(): void
    {
        $this->manager($this->site);
        $this->signInTo()->assertRedirect('/kutular');
        $this->assertSame([], $this->server->asked);
    }

    public function test_the_mail_server_is_asked_only_for_somebody_who_may_sign_in(): void
    {
        $this->accepted();
        $this->signInTo('muhasebe@ceyiz.test', 'x')->assertStatus(422);
        MailManager::query()->update(['disabled_at' => now()]);
        $asked = count($this->server->asked);
        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertStatus(422);
        $this->assertCount($asked, $this->server->asked);
        Sleep::assertSleptTimes(2);
    }

    public function test_all_visitors_together_stay_below_the_ban_and_a_known_network_keeps_one_try(): void
    {
        $this->accepted('2001:db8:aaaa:1::1');
        foreach (range(1, MailboxLoginBudget::UNKNOWN_NETWORKS) as $i) {
            $this->from6("2001:db8:2:{$i}::1", 'yanlis')->assertStatus(422);
        }
        $this->from6('2001:db8:2:9::1', 'kutu-sifresi-1')->assertStatus(429)->assertSee('15 dakika');
        // Right passwords cost nothing.
        foreach (range(1, 3) as $ignored) {
            $this->jar = [];
            $this->from6('2001:db8:aaaa:1::1', 'kutu-sifresi-1')->assertRedirect('/kutular');
        }
        $this->jar = [];
        $this->from6('2001:db8:aaaa:1::1', 'yanlis')->assertStatus(422);
        $this->from6('2001:db8:aaaa:1::1', 'kutu-sifresi-1')->assertStatus(429);

        $this->travel(12)->minutes();
        $this->from6('2001:db8:2:9::1', 'kutu-sifresi-1')->assertRedirect('/kutular');
    }

    public function test_attempts_come_back_only_after_a_quiet_time(): void
    {
        $budget = app(MailboxLoginBudget::class);
        // One every nine minutes: mailcow would count them all.
        foreach (range(1, MailboxLoginBudget::UNKNOWN_NETWORKS) as $ignored) {
            $this->assertNotNull($budget->take(false));
            $this->travel(9)->minutes();
        }
        $this->assertNull($budget->take(false));
        $this->assertNotNull($budget->take(true));
        $this->travel(10)->minutes();
        $this->assertNull($budget->take(true));
        // Asking in vain does not make the wait longer.
        $this->travel(2)->minutes();
        $this->assertNotNull($budget->take(false));
    }

    public function test_a_password_changed_in_webmail_ends_the_sessions(): void
    {
        $this->accepted();
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        $this->mailcow->mailboxes[self::INFO]['attributes']['passwd_update'] = '2026-12-24 10:00:00';
        $this->travel(61)->seconds();
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
    }

    public function test_a_session_survives_while_mailcow_does_not_answer(): void
    {
        $this->accepted();
        $this->mailcow->httpStatus = 500;
        $this->travel(61)->seconds();
        $this->browse('GET', self::PORTAL.'/musteri')->assertOk();
        $this->jar = [];
        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertRedirect('/kutular');
        $this->mailcow->httpStatus = null;
        $this->travel(61)->seconds();
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        $this->mailcow->mailboxes[self::INFO]['attributes']['passwd_update'] = 'x';
        $this->travel(61)->seconds();
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
    }

    public function test_a_session_opened_with_a_password_of_plane_ends_when_the_mailbox_takes_over(): void
    {
        SiteComailDomain::query()->update(['mailcow_active' => false]);
        $this->manager($this->site, self::INFO);
        $this->signInTo(self::INFO)->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        SiteComailDomain::query()->update(['mailcow_active' => true]);
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
    }

    public function test_when_the_mail_server_is_down_the_page_says_so(): void
    {
        $this->accepted();
        $this->server->down = true;
        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertStatus(503)->assertSee('ulaşılamıyor')->assertDontSee('şifre yanlış');
    }

    public function test_a_password_changed_through_plane_ends_the_sessions(): void
    {
        $this->accepted();
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        $link = app(MailPasswordLinks::class)->create($this->site, self::INFO, 'ops');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        app(MailPasswordLinks::class)->consume(basename($link['url']), 'Yepyeni-kutu-1!');
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');

        $this->signInTo(self::INFO, 'kutu-sifresi-1')->assertRedirect('/kutular');
        $this->api('PATCH', '/mailboxes/'.self::INFO, ['password' => 'Panelden-yeni-1!'])->assertOk();
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
    }

    public function test_a_forgotten_mailbox_password_points_to_support_and_mails_nothing(): void
    {
        $this->accepted();
        Queue::fake();
        foreach ([self::INFO, 'kimse@ceyiz.test'] as $email) {
            $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => $email])->assertOk()->assertSee('support@codron.co');
        }
        Queue::assertNothingPushed();
        MailManager::query()->update(['password' => Hash::make(self::PASSWORD)]);
        $this->assertNull(app(MailManagers::class)->createReset(self::INFO));
    }

    public function test_an_address_here_without_a_mailbox_cannot_be_invited(): void
    {
        try {
            app(MailManagers::class)->invite($this->site, 'yok@ceyiz.test', null, 'ops');
            $this->fail('Invited an address without a mailbox.');
        } catch (ComailException $exception) {
            $this->assertSame('mailbox_missing', $exception->error);
        }
        $this->assertSame(0, MailManager::query()->count());
    }

    private function invite(): string
    {
        return app(MailManagers::class)->invite($this->site, self::INFO, null, 'ops')['url'];
    }

    private function accepted(string $ip = '2001:db8:aaaa:1::1'): void
    {
        $this->browse('POST', $this->invite(), ['password' => 'kutu-sifresi-1'], ['X-Forwarded-For' => $ip])->assertRedirect('/kutular');
    }

    private function from6(string $ip, string $password): TestResponse
    {
        return $this->browse('POST', self::PORTAL.'/giris', ['email' => self::INFO, 'password' => $password], ['X-Forwarded-For' => $ip]);
    }
}
