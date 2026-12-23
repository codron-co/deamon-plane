<?php

namespace Tests\Feature\MailCustomers;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Jobs\SendMailManagerResetJob;
use App\Models\MailManager;
use App\Models\Site;
use App\Models\User;
use App\Services\MailCustomers\MailManagers;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\MailCustomers\Support\PortalBrowser;
use Tests\TestCase;

/**
 * The customer host and its sign-in (plan Task 5).
 */
class MailPortalAuthTest extends TestCase
{
    use PortalBrowser;
    use RefreshDatabase;

    private const STAFF = 'https://plane.example.test';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBrowser();
        $this->site = Site::factory()->mailOnly()->create(['name' => 'Çeyiz Yolu', 'primary_domain' => 'ceyizyolu.test']);
    }

    // ── Host ────────────────────────────────────────────────────────────

    #[DataProvider('staffPaths')]
    public function test_the_rest_of_plane_does_not_exist_on_the_customer_host(string $method, string $path): void
    {
        $this->browse($method, self::PORTAL.$path)->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function staffPaths(): array
    {
        $paths = [
            ['GET', '/login'], ['POST', '/login'], ['GET', '/sites'], ['GET', '/mail-customers'], ['GET', '/activity'], ['GET', '/settings'],
            ['POST', '/mcp'], ['OPTIONS', '/login'], ['POST', '/'],
            ['GET', '/internal/site/v1/comail/overview'], ['GET', '/internal/ops/v1/watch-list'], ['POST', '/webhooks/github'],
            ['GET', '/pay/x/'.str_repeat('a', 48)], ['POST', '/pay/callback/paytr'], ['GET', '/deamon'], ['GET', '/instagram/gizlilik'],
            ['POST', '/api/scraper/charge'], ['GET', '/platform-mail/unsubscribe'], ['GET', '/yok'], ['DELETE', '/giris'],
        ];

        return array_combine(array_map(static fn (array $row): string => implode(' ', $row), $paths), $paths);
    }

    public function test_every_route_of_the_app_is_either_bound_to_the_customer_host_or_closed_on_it(): void
    {
        $open = [];
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if ($route->getDomain() === 'posta.codron.co') {
                $open[] = $route->uri();

                continue;
            }
            $uri = preg_replace('/\{[^}]+\}/', 'x', $route->uri());
            if (in_array($uri, ['up', '/'], true)) {
                continue;
            }
            $this->assertSame(404, $this->browse($route->methods()[0], self::PORTAL.'/'.$uri)->getStatusCode(), $uri);
        }
        $this->assertContains('giris', $open);
    }

    public function test_the_customer_pages_do_not_exist_elsewhere(): void
    {
        foreach (['/giris', '/davet/x', '/sifremi-unuttum', '/sifre-belirle/x', '/sifre/x', '/kutular', '/paket', '/musteri', '/api/mailboxes'] as $path) {
            $this->browse('GET', self::STAFF.$path)->assertNotFound();
            $this->browse('GET', 'https://mcp.codron.co'.$path)->assertNotFound();
        }
        foreach (['/giris', '/cikis', '/api/mailboxes'] as $path) {
            $this->browse('POST', self::STAFF.$path)->assertNotFound();
        }
    }

    public function test_a_forged_forwarded_host_opens_neither_side(): void
    {
        foreach (['/giris', '/kutular', '/sifre/x'] as $path) {
            $this->browse('GET', self::STAFF.$path, [], ['X-Forwarded-Host' => 'posta.codron.co'])->assertNotFound();
        }
        foreach (['/login', '/sites', '/mcp'] as $path) {
            $this->browse('GET', self::PORTAL.$path, [], ['X-Forwarded-Host' => 'plane.example.test'])->assertNotFound();
        }
    }

    public function test_root_health_and_headers(): void
    {
        // Relative: a URL built here would say http behind the proxy.
        $this->assertSame('/kutular', $this->browse('GET', self::PORTAL)->assertStatus(302)->headers->get('Location'));
        $this->browse('GET', self::PORTAL.'/up')->assertOk();
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
        // The ops IP list guards staff pages only.
        config(['ops.access.ip_allowlist' => '203.0.113.9']);
        $page = $this->browse('GET', self::PORTAL.'/giris')->assertOk()->assertSee('Giriş yap');
        $this->browse('GET', self::STAFF.'/login')->assertForbidden();

        $csp = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('unsafe', $csp);
        $this->assertSame('nosniff', $page->headers->get('X-Content-Type-Options'));
        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $page->headers->get('X-Robots-Tag'));
    }

    // ── Cookie and guard ────────────────────────────────────────────────

    public function test_the_session_cookie_belongs_to_this_host_only(): void
    {
        config(['session.domain' => '.codron.co']);
        $cookies = $this->browse('GET', self::PORTAL.'/giris')->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('__Host-mail-portal', $cookies[0]->getName());
        $this->assertNull($cookies[0]->getDomain());
        $this->assertTrue($cookies[0]->isSecure());
        $this->assertTrue($cookies[0]->isHttpOnly());
        $this->assertSame('lax', $cookies[0]->getSameSite());
        $this->assertSame('/', $cookies[0]->getPath());
    }

    public function test_a_staff_session_is_worthless_here_and_a_manager_session_there(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create(['email' => 'ops@codron.co', 'password' => Hash::make('staff-password-1')]);
        $user->assignRole(OpsRole::SuperAdmin->value);
        $this->browse('POST', self::STAFF.'/login', ['email' => 'ops@codron.co', 'password' => 'staff-password-1'])->assertRedirect();
        $this->browse('GET', self::STAFF.'/account')->assertOk();
        $staffCookies = $this->jar['plane.example.test'];

        // The same cookies, also under the name this host reads.
        $this->jar['posta.codron.co'] = $staffCookies + ['__Host-mail-portal' => (string) $staffCookies[config('session.cookie')]];
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
        $this->api('GET', '/mailboxes')->assertUnauthorized();
        $this->jar['posta.codron.co'] = [];
        // Staff credentials do not sign in here.
        $this->signInTo('ops@codron.co', 'staff-password-1')->assertStatus(422);

        $manager = $this->manager($this->site);
        $this->jar = [];
        $this->signInTo()->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        $portal = (string) $this->jar['posta.codron.co']['__Host-mail-portal'];
        $this->jar['plane.example.test'] = ['__Host-mail-portal' => $portal, (string) config('session.cookie') => $portal];
        $this->browse('GET', self::STAFF.'/account')->assertRedirect(self::STAFF.'/login');
        $this->jar = [];
        $this->browse('POST', self::STAFF.'/login', ['email' => $manager->email, 'password' => self::PASSWORD]);
        $this->browse('GET', self::STAFF.'/account')->assertRedirect(self::STAFF.'/login');
    }

    // ── Sign-in ─────────────────────────────────────────────────────────

    public function test_signing_in_renews_the_session_and_signing_out_ends_it(): void
    {
        $this->manager($this->site);
        $this->browse('GET', self::PORTAL.'/giris');
        $before = $this->jar['posta.codron.co'];
        $this->signInTo(' AYSE@example.com ')->assertRedirect('/kutular');
        $after = $this->jar['posta.codron.co'];

        $this->browse('GET', self::PORTAL.'/kutular')->assertOk()->assertSee('Çeyiz Yolu');
        $this->assertNotNull(MailManager::query()->sole()->last_login_at);
        $this->browse('GET', self::PORTAL.'/giris')->assertRedirect('/kutular');

        $this->jar['posta.codron.co'] = $before;
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');

        $this->jar['posta.codron.co'] = $after;
        $this->browse('POST', self::PORTAL.'/cikis')->assertRedirect('/giris');
        $this->jar['posta.codron.co'] = $after;
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
    }

    public function test_unknown_wrong_closed_and_invited_get_the_same_answer(): void
    {
        $this->manager($this->site);
        $closed = Site::factory()->mailOnly()->create(['primary_domain' => 'kapali.test']);
        $this->manager($closed, 'kapali@example.com');
        $closed->forceFill(['status' => SiteStatus::Stopped])->save();
        app(MailManagers::class)->invite($this->site, 'davetli@example.com', null, 'ops');

        $pages = [];
        foreach (['ayse@example.com' => 'yanlis-bir-sifre', 'kimse@example.com' => self::PASSWORD, 'kapali@example.com' => self::PASSWORD, 'davetli@example.com' => ''] as $email => $password) {
            $response = $this->signInTo($email, $password)->assertStatus(422);
            $pages[] = str_replace([$email, $this->token($response->getContent())], '', (string) $response->getContent());
        }
        $this->assertCount(1, array_unique($pages));
        $this->browse('POST', self::PORTAL.'/giris', ['email' => ['x'], 'password' => ['y']])->assertStatus(422);
    }

    public function test_sign_in_is_throttled_per_person_and_per_address(): void
    {
        $this->manager($this->site);
        foreach (['ayse@example.com', 'kimse@example.com'] as $email) {
            foreach (range(1, 5) as $ignored) {
                $this->signInTo($email, 'yanlis')->assertStatus(422);
            }
            $this->signInTo($email, self::PASSWORD)->assertStatus(429)->assertSee('Çok fazla deneme');
        }

        $this->travel(6)->minutes();
        $this->signInTo()->assertRedirect('/kutular');
        foreach (range(1, 17) as $i) {
            $this->signInTo("kisi{$i}@example.com", 'yanlis')->assertStatus(422);
        }
        $this->signInTo('yeni@example.com', 'yanlis')->assertStatus(429);
        $this->signInTo()->assertStatus(429);
    }

    public function test_one_ipv6_network_counts_as_one_address(): void
    {
        $this->manager($this->site);
        foreach (range(1, 5) as $i) {
            $this->from6('2001:db8:1:1::'.$i, 'ayse@example.com')->assertStatus(422);
        }
        $this->from6('2001:db8:1:1:ffff::9', 'ayse@example.com')->assertStatus(429);
        $this->from6('2001:db8:1:2::1', 'ayse@example.com')->assertStatus(422);

        // The per-address ceilings of the pages, too.
        foreach (range(1, 10) as $i) {
            $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => "k{$i}@example.com"], ['X-Forwarded-For' => '2001:db8:1:3::'.$i])->assertOk();
        }
        $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => 'k11@example.com'], ['X-Forwarded-For' => '2001:db8:1:3::11'])->assertStatus(429);
        foreach (range(1, 20) as $i) {
            $this->browse('POST', self::PORTAL.'/sifre/x', [], ['X-Forwarded-For' => '2001:db8:1:4::'.dechex($i)])->assertGone();
        }
        $this->browse('POST', self::PORTAL.'/sifre/x', [], ['X-Forwarded-For' => '2001:db8:1:4::ff'])->assertStatus(429);
    }

    public function test_guessing_from_many_networks_is_stopped_without_locking_the_owner_out(): void
    {
        $this->manager($this->site);
        $home = '2001:db8:aaaa:1::1';
        $this->from6($home, 'ayse@example.com', self::PASSWORD)->assertRedirect('/kutular');

        $answers = [];
        foreach (['ayse@example.com', 'kimse@example.com'] as $email) {
            foreach (range(1, 60) as $i) {
                $answers[$email][] = $this->from6('2001:db8:2:'.dechex($i).'::1', $email)->getStatusCode();
            }
        }
        // Unknown accounts behave the same.
        $this->assertSame($answers['ayse@example.com'], $answers['kimse@example.com']);
        $this->assertSame([422 => 50, 429 => 10], array_count_values($answers['ayse@example.com']));
        // A new network waits even with the right password; it is told nothing.
        $this->from6('2001:db8:3:1::1', 'ayse@example.com', self::PASSWORD)->assertStatus(429)->assertSee('Çok fazla deneme');

        // The owner's own network goes on, from another device as well.
        $this->jar = [];
        $this->from6('2001:db8:aaaa:1::99', 'ayse@example.com', self::PASSWORD)->assertRedirect('/kutular');

        // An hour later new networks may try again.
        $this->travel(61)->minutes();
        $this->jar = [];
        $this->from6('2001:db8:3:2::1', 'ayse@example.com', self::PASSWORD)->assertRedirect('/kutular');
    }

    public function test_a_known_network_is_forgotten_after_thirty_days(): void
    {
        $this->manager($this->site);
        $this->from6('2001:db8:aaaa:1::1', 'ayse@example.com', self::PASSWORD)->assertRedirect('/kutular');
        $this->travel(31)->days();
        foreach (range(1, 50) as $i) {
            $this->from6('2001:db8:2:'.dechex($i).'::1', 'ayse@example.com');
        }
        $this->jar = [];
        $this->from6('2001:db8:aaaa:1::1', 'ayse@example.com', self::PASSWORD)->assertStatus(429);
    }

    public function test_after_a_reset_with_only_an_invitation_the_page_says_what_to_do(): void
    {
        $manager = $this->manager($this->site);
        $managers = app(MailManagers::class);
        $managers->revoke($this->site, $manager, 'ops');
        $managers->invite($this->site, 'ayse@example.com', null, 'ops');
        $url = $managers->createReset('ayse@example.com')['url'];
        $this->browse('POST', $url, ['password' => 'yepyeni-uzun-sifre', 'password_confirmation' => 'yepyeni-uzun-sifre'])->assertRedirect('/giris');
        $this->browse('GET', self::PORTAL.'/giris')->assertSee('davet');
        $this->signInTo('ayse@example.com', 'yepyeni-uzun-sifre')->assertStatus(422);
    }

    public function test_writes_need_the_page_token(): void
    {
        $this->manager($this->site);
        $this->withCsrfCheck();
        $this->signInTo()->assertRedirect('/giris');
        $page = $this->browse('GET', self::PORTAL.'/giris')->assertSee('Sayfa uzun süre açık kaldı');
        $this->browse('POST', self::PORTAL.'/giris', ['_token' => $this->token($page->getContent()), 'email' => 'ayse@example.com', 'password' => self::PASSWORD])->assertRedirect('/kutular');

        $this->api('POST', '/mailboxes')->assertStatus(419)->assertJsonPath('error', 'page_expired');
        $this->api('DELETE', '/mailboxes/info@ceyizyolu.test')->assertStatus(419);
        $this->browse('PUT', self::PORTAL.'/favoriler', ['address' => 'x'], json: true)->assertStatus(419);
        $this->browse('POST', self::PORTAL.'/cikis')->assertRedirect('/giris');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();

        $csrf = json_decode(html_entity_decode((string) preg_replace('/.*data-mail-panel="([^"]+)".*/s', '$1', (string) $this->browse('GET', self::PORTAL.'/kutular')->getContent())), true)['csrf'];
        $this->browse('PUT', self::PORTAL.'/favoriler', ['address' => 'x'], ['X-CSRF-TOKEN' => $csrf], true)->assertNotFound();
    }

    // ── Losing access ───────────────────────────────────────────────────

    public function test_a_revoked_disabled_or_closed_customer_is_out_at_the_next_request(): void
    {
        $manager = $this->manager($this->site);
        $end = function (callable $change, callable $undo): void {
            $this->jar = [];
            $this->signInTo()->assertRedirect('/kutular');
            $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
            $change();
            $this->api('GET', '/mailboxes')->assertUnauthorized()->assertJsonPath('error', 'signed_out');
            $undo();
            // The session itself is gone, not only hidden while the access was missing.
            $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
        };

        $end(fn () => $manager->forceFill(['disabled_at' => now()])->save(), fn () => $manager->forceFill(['disabled_at' => null])->save());
        $end(fn () => $this->site->forceFill(['status' => SiteStatus::Stopped])->save(), fn () => $this->site->forceFill(['status' => SiteStatus::Active])->save());
        $end(fn () => $this->site->delete(), fn () => $this->site->restore());
        $end(fn () => app(MailManagers::class)->revoke($this->site, $manager, 'ops'), fn () => $this->manager($this->site));
    }

    public function test_a_new_password_ends_the_other_sessions(): void
    {
        $this->manager($this->site);
        $this->signInTo();
        $old = $this->jar;
        $this->jar = [];

        $url = (string) app(MailManagers::class)->createReset('ayse@example.com')['url'];
        $this->browse('GET', $url)->assertOk()->assertSee('ayse@example.com');
        $this->browse('POST', $url, ['password' => 'kisa', 'password_confirmation' => 'kisa'])->assertStatus(422)->assertSee('en az 12');
        $this->browse('POST', $url, ['password' => 'yepyeni-uzun-sifre', 'password_confirmation' => 'baska'])->assertStatus(422);
        $this->browse('POST', $url, ['password' => 'yepyeni-uzun-sifre', 'password_confirmation' => 'yepyeni-uzun-sifre'])->assertRedirect('/giris');
        $this->browse('GET', self::PORTAL.'/giris')->assertSee('Şifreniz değişti');
        $this->browse('GET', $url)->assertGone();

        $this->jar = $old;
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
        $this->signInTo('ayse@example.com', 'yepyeni-uzun-sifre')->assertRedirect('/kutular');
    }

    // ── Forgotten password ──────────────────────────────────────────────

    public function test_forgot_password_answers_the_same_for_everybody(): void
    {
        Queue::fake();
        $this->manager($this->site);
        $pages = [];
        foreach (['ayse@example.com', 'kimse@example.com'] as $email) {
            $pages[] = str_replace($email, '', (string) $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => $email])->assertOk()->getContent());
        }
        $this->assertSame($pages[0], $pages[1]);
        // The same work for both: a queued job that looks the address up later.
        Queue::assertPushed(SendMailManagerResetJob::class, 2);
        $this->assertNull(MailManager::query()->where('email', 'ayse@example.com')->sole()->reset_token_hash);

        foreach (range(1, 4) as $ignored) {
            $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => 'ayse@example.com'])->assertOk();
        }
        Queue::assertPushed(SendMailManagerResetJob::class, 4);
        $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => 'bozuk'])->assertStatus(422);
        foreach (range(1, 3) as $ignored) {
            $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => 'x@example.com']);
        }
        $this->browse('POST', self::PORTAL.'/sifremi-unuttum', ['email' => 'y@example.com'])->assertStatus(429);
    }

    // ── Invitation and customers ────────────────────────────────────────

    public function test_an_invitation_opens_the_customer_once(): void
    {
        $url = app(MailManagers::class)->invite($this->site, 'ayse@example.com', 'Ayşe', 'ops')['url'];
        foreach (range(1, 2) as $ignored) {
            $this->browse('GET', $url)->assertOk()->assertSee('Çeyiz Yolu')->assertSee('ayse@example.com');
        }
        $this->browse('POST', $url, ['password' => self::PASSWORD, 'password_confirmation' => 'x'])->assertStatus(422);
        $this->browse('POST', $url, ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
        $this->browse('GET', $url)->assertGone()->assertSee('Bu davet artık kullanılamıyor');
        $this->browse('POST', $url, ['password' => 'baska-uzun-sifre', 'password_confirmation' => 'baska-uzun-sifre'])->assertGone();
    }

    public function test_guessing_the_password_through_an_invitation_is_throttled(): void
    {
        $this->manager($this->site);
        $second = Site::factory()->mailOnly()->create(['primary_domain' => 'ikinci.test']);
        $url = app(MailManagers::class)->invite($second, 'ayse@example.com', null, 'ops')['url'];
        $this->browse('GET', $url)->assertSee('Mevcut şifreniz');
        foreach (range(1, 5) as $ignored) {
            $this->browse('POST', $url, ['password' => 'yanlis-bir-sifre'])->assertStatus(422)->assertSee('Şifre yanlış');
        }
        $this->browse('POST', $url, ['password' => self::PASSWORD])->assertStatus(429);
    }

    public function test_somebody_with_two_customers_picks_one_and_only_own_ones(): void
    {
        $second = Site::factory()->mailOnly()->create(['name' => 'İkinci Müşteri', 'primary_domain' => 'ikinci.test']);
        $foreign = Site::factory()->mailOnly()->create(['name' => 'Yabancı', 'primary_domain' => 'yabanci.test']);
        $this->manager($this->site);
        $manager = $this->manager($second);

        $this->signInTo()->assertRedirect('/musteri');
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/musteri');
        $this->api('GET', '/mailboxes')->assertStatus(409)->assertJsonPath('error', 'choose_customer');
        $this->browse('GET', self::PORTAL.'/musteri')->assertOk()->assertSee('Çeyiz Yolu')->assertSee('İkinci Müşteri')->assertDontSee('Yabancı');

        $this->browse('POST', self::PORTAL.'/musteri', ['customer' => $foreign->id])->assertRedirect('/musteri');
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/musteri');
        $this->browse('POST', self::PORTAL.'/musteri', ['customer' => $second->id])->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk()->assertSee('İkinci Müşteri')->assertDontSee('Çeyiz Yolu')->assertSee('Müşteri değiştir');

        // Losing the open customer ends the session, though another one is left.
        app(MailManagers::class)->revoke($second, $manager, 'ops');
        $this->browse('GET', self::PORTAL.'/kutular')->assertRedirect('/giris');
        $this->signInTo()->assertRedirect('/kutular');
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk()->assertSee('Çeyiz Yolu')->assertDontSee('Müşteri değiştir');
    }

    private function token(string|false $html): string
    {
        preg_match('/name="_token" value="([^"]+)"/', (string) $html, $found);

        return $found[1] ?? '';
    }

    private function from6(string $ip, string $email, string $password = 'yanlis'): TestResponse
    {
        return $this->browse('POST', self::PORTAL.'/giris', ['email' => $email, 'password' => $password], ['X-Forwarded-For' => $ip]);
    }
}
