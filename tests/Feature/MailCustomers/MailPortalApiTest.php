<?php

namespace Tests\Feature\MailCustomers;

use App\Models\AuditLog;
use App\Models\MailOrder;
use App\Models\MailPasswordLink;
use App\Models\Site;
use App\Services\Billing\MailBilling;
use App\Services\Billing\PayLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Tests\Feature\Comail\Support\BillingTestHelpers;
use Tests\Feature\MailCustomers\Support\PortalBrowser;
use Tests\TestCase;

/**
 * The CMS mail API for a signed-in customer: the same list, and nobody else's mail (plan Task 5).
 */
class MailPortalApiTest extends TestCase
{
    use BillingTestHelpers;
    use PortalBrowser;
    use RefreshDatabase;

    private Site $own;

    private Site $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBilling();
        $this->setUpBrowser();
        $this->billingSettings();
        $package = $this->businessPackage();
        foreach (['own' => 'benim.test', 'foreign' => 'yabanci.test'] as $key => $domain) {
            $this->{$key} = Site::factory()->mailOnly()->create(['name' => $domain, 'primary_domain' => $domain, 'mail_package_id' => $package->id]);
            $this->comailDomain($this->{$key}, $domain);
            $this->mailcow->addMailbox('info@'.$domain, 512);
            $this->mailcow->passwords['info@'.$domain] = 'eski';
        }
        $this->manager($this->own);
    }

    public function test_the_list_is_the_one_of_the_cms_without_site_smtp(): void
    {
        $portal = $this->endpoints(fn (Route $route): ?string => $route->getDomain() === 'posta.codron.co' && str_starts_with($route->uri(), 'api/') ? substr($route->uri(), 3) : null);
        $cms = $this->endpoints(fn (Route $route): ?string => str_starts_with($route->uri(), 'internal/site/v1/comail/') ? substr($route->uri(), 23) : null);
        $cms = array_values(array_filter($cms, static fn (string $row): bool => ! str_contains($row, ' /smtp-')));

        $this->assertGreaterThan(40, count($portal));
        $this->assertSame($cms, $portal);
    }

    public function test_every_endpoint_is_closed_without_sign_in(): void
    {
        $this->mailcow->calls = [];
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if ($route->getDomain() !== 'posta.codron.co' || ! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $path = strtr($route->uri(), ['{address}' => 'info@benim.test', '{domain}' => 'benim.test', '{list}' => 'allow', '{id}' => '1']);
            $this->browse($route->methods()[0], self::PORTAL.'/'.$path)
                ->assertUnauthorized()->assertJsonPath('ok', false)->assertJsonPath('error', 'signed_out');
        }
        $this->browse('PUT', self::PORTAL.'/favoriler')->assertUnauthorized();
        $this->assertSame([], $this->mailcow->calls);
    }

    public function test_a_manager_sees_and_changes_only_the_own_mail(): void
    {
        $this->signInTo()->assertRedirect('/kutular');
        $this->mailcow->aliases[901] = ['id' => 901, 'address' => 'satis@yabanci.test', 'goto' => 'info@yabanci.test', 'domain' => 'yabanci.test', 'active' => 1];
        $this->mailcow->bcc[902] = ['id' => 902, 'local_dest' => 'info@yabanci.test', 'bcc_dest' => 'info@yabanci.test', 'active' => 1, 'type' => 'sender', 'domain' => 'yabanci.test'];
        $this->mailcow->syncjobs[903] = ['id' => 903, 'user2' => 'info@yabanci.test', 'host1' => 'imap.example.com', 'port1' => 993, 'user1' => 'x', 'enc1' => 'SSL', 'active' => 1];
        $this->mailcow->quarantine[904] = ['id' => 904, 'qid' => 'Q904', 'rcpt' => 'info@yabanci.test', 'sender' => 's@example.com', 'subject' => 'Gizli konu', 'score' => 20, 'created' => time(), 'notified' => 0, 'virus_flag' => 0, 'action' => 'reject'];
        $order = $this->order($this->foreign);

        $this->api('GET', '/overview')->assertOk()->assertJsonPath('domains.0.domain', 'benim.test')->assertJsonCount(1, 'domains');
        $this->api('GET', '/mailboxes')->assertOk()->assertJsonCount(1, 'mailboxes')->assertJsonPath('mailboxes.0.address', 'info@benim.test');
        foreach (['/overview', '/mailboxes', '/aliases', '/collector', '/migrations', '/quarantine', '/security', '/billing'] as $path) {
            $body = (string) $this->api('GET', $path)->assertOk()->getContent();
            $this->assertStringNotContainsString('yabanci.test', $body, $path);
            $this->assertStringNotContainsString('Gizli konu', $body, $path);
            $this->assertStringNotContainsString($order->id, $body, $path);
        }

        $before = $this->mailcowState();
        $foreign = '/mailboxes/info@yabanci.test';
        $calls = [
            ['PATCH', $foreign, ['active' => false]], ['PATCH', $foreign, ['password' => 'calinti-sifre']], ['DELETE', $foreign, []],
            ['POST', $foreign.'/password-link', []], ['GET', $foreign.'/autoreply', []],
            ['PUT', $foreign.'/autoreply', ['enabled' => true, 'subject' => 'x', 'body' => 'y']], ['POST', $foreign.'/webmail-login', []],
            ['GET', $foreign.'/spam', []], ['PUT', $foreign.'/spam', ['level' => 'strict']], ['POST', $foreign.'/spam/allow', ['value' => 'a@example.com']],
            ['POST', '/mailboxes', ['local_part' => 'yeni', 'domain' => 'yabanci.test', 'password' => 'uzun-sifre-1']],
            ['POST', '/aliases', ['address' => 'x@yabanci.test', 'goto' => ['a@example.com']]],
            ['PATCH', '/aliases/901', ['active' => false]], ['DELETE', '/aliases/901', []],
            ['PUT', '/collector/catch-all', ['domain' => 'yabanci.test', 'target' => 'info@benim.test', 'enabled' => true]],
            ['PUT', '/collector/catch-all', ['domain' => 'benim.test', 'target' => 'info@yabanci.test', 'enabled' => true]],
            ['POST', '/collector/copies', ['mailbox' => 'info@yabanci.test', 'target' => 'info@benim.test']],
            ['PATCH', '/collector/copies/902', ['active' => false]], ['DELETE', '/collector/copies/902', []],
            ['POST', '/migrations', ['mailbox' => 'info@yabanci.test', 'host' => 'imap.example.com', 'port' => 993, 'user' => 'x', 'password' => 'y', 'security' => 'SSL']],
            ['DELETE', '/migrations/903', []], ['POST', '/quarantine/904/release', []], ['DELETE', '/quarantine/904', []],
            ['GET', '/domains/yabanci.test/dns', []], ['POST', '/domains/yabanci.test/dns', []], ['POST', '/domains/yabanci.test/activate', []],
            ['POST', '/domains/yabanci.test/dmarc', ['policy' => 'reject']], ['DELETE', '/domains/yabanci.test', []], ['POST', '/domains', ['domain' => 'yabanci.test']],
            ['POST', '/billing/orders/'.$order->id.'/transfer-reported', []], ['POST', '/billing/orders/'.$order->id.'/cancel', []],
        ];
        foreach ($calls as [$method, $path, $data]) {
            $response = $this->api($method, $path, $data);
            $this->assertContains($response->getStatusCode(), [404, 422], $method.' '.$path);
            $this->assertNotEmpty($response->json('error'), $method.' '.$path);
        }
        $this->api('POST', '/mailboxes/bulk', ['action' => 'delete', 'addresses' => ['info@yabanci.test']])->assertOk()->assertJsonPath('results.0.ok', false);

        $this->assertSame($before, $this->mailcowState());
        $this->assertSame(MailOrder::STATUS_AWAITING_TRANSFER, $order->fresh()->status);
        $this->assertSame(0, MailPasswordLink::query()->count());
    }

    public function test_nothing_the_browser_sends_names_the_customer_or_the_actor(): void
    {
        $this->signInTo();
        $spoof = ['site_id' => $this->foreign->id, 'mailSite' => $this->foreign->id, 'customer' => $this->foreign->id, 'actor' => 'ops@codron.co', 'manager' => 'baska@example.com', 'source' => 'ops'];
        $this->browse('GET', self::PORTAL.'/api/mailboxes?'.http_build_query($spoof), [], ['X-Deamon-Site' => (string) $this->foreign->id], true)
            ->assertJsonPath('mailboxes.0.address', 'info@benim.test')->assertJsonCount(1, 'mailboxes');
        $this->api('PATCH', '/mailboxes/info@benim.test', $spoof + ['name' => 'Bilgi'])->assertOk();
        $this->api('POST', '/mailboxes/info@benim.test/password-link', $spoof)->assertCreated();

        $rows = AuditLog::query()->whereIn('action', ['comail.mailbox_updated', 'comail.password_link_created'])->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNull($row->actor_user_id);
            $this->assertSame((string) $this->own->id, $row->subject_id);
            $this->assertSame('portal', $row->after['source']);
            $this->assertSame('ayse@example.com', $row->after['manager']);
        }
        $this->assertSame('ayse@example.com', MailPasswordLink::query()->sole()->created_by);
    }

    public function test_a_signed_cms_call_is_still_recorded_as_cms(): void
    {
        $site = $this->comailSite();
        $this->comailDomain($site);
        $this->mailcow->addMailbox('info@acme.test', 512);
        $this->signed('PATCH', '/mailboxes/info@acme.test', $site, ['name' => 'Bilgi', 'actor' => 'x', 'source' => 'ops'])->assertOk();
        $after = AuditLog::query()->where('action', 'comail.mailbox_updated')->sole()->after;
        $this->assertSame('cms', $after['source']);
        $this->assertArrayNotHasKey('manager', $after);
    }

    public function test_a_password_link_made_here_opens_without_sign_in(): void
    {
        $this->signInTo();
        $url = (string) $this->api('POST', '/mailboxes/info@benim.test/password-link')->assertCreated()->json('url');
        $this->jar = [];
        $this->browse('POST', $url, ['password' => 'yeni-sifre-12', 'password_confirmation' => 'yeni-sifre-12'])->assertOk();
        $this->assertSame('yeni-sifre-12', $this->mailcow->passwords['info@benim.test']);
    }

    public function test_card_checkout_opens_on_plane_and_comes_back_here(): void
    {
        config(['app.url' => 'https://plane.example.test']);
        $this->signInTo();
        foreach ([null, '/paket', 'https://plane.example.test/mail-customers', 'https://benim.test/x'] as $sent) {
            $made = $this->api('POST', '/billing/orders', [
                'package' => 'business', 'period' => 'monthly', 'method' => 'paytr', 'billing' => $this->billingDetails(), 'return_url' => $sent,
            ])->assertCreated();
            $order = MailOrder::query()->findOrFail($made->json('order.id'));
            $this->assertSame('https://plane.example.test/pay/'.$order->id.'/'.PayLink::token($order), $made->json('checkout_url'));
            $this->assertSame('https://posta.codron.co/paket', $order->return_url);
            $this->assertStringStartsWith('https://posta.codron.co/paket?comail_order=', (string) app(MailBilling::class)->returnUrl($order, 'paid'));
        }
        $this->assertSame('portal', AuditLog::query()->where('action', 'comail.order_created')->firstOrFail()->after['source']);

        // The checkout itself is public on Plane's host and leads back to the customer host.
        $this->browse('GET', (string) $made->json('checkout_url'))->assertOk();
        $order->forceFill(['status' => MailOrder::STATUS_PAID])->save();
        $done = (string) $this->browse('GET', 'https://plane.example.test/pay/'.$order->id.'/'.PayLink::token($order).'/done/ok')->assertOk()->getContent();
        $this->assertStringContainsString('posta.codron.co', $done);
    }

    public function test_webmail_login_leaves_for_the_mail_host(): void
    {
        $this->signInTo();
        $url = (string) $this->api('POST', '/mailboxes/info@benim.test/webmail-login')->assertOk()->json('url');
        $this->assertContains(parse_url($url, PHP_URL_HOST), ['mail.example.test', 'mail.benim.test']);
    }

    public function test_favorites_are_kept_per_customer_and_only_for_own_domains(): void
    {
        $this->signInTo();
        $put = fn (string $address, bool $on) => $this->browse('PUT', self::PORTAL.'/favoriler', ['address' => $address, 'favorite' => $on], json: true);
        $put('INFO@benim.test', true)->assertOk()->assertJsonPath('favorites', ['info@benim.test']);
        $put('info@yabanci.test', true)->assertNotFound();
        $this->browse('GET', self::PORTAL.'/yonlendirmeler')->assertOk()->assertSee('info@benim.test')->assertSee('yonlendirmeler');
        $put('info@benim.test', false)->assertOk()->assertJsonPath('favorites', []);
    }

    public function test_the_customer_has_the_same_ceiling_as_the_signed_api(): void
    {
        $this->signInTo();
        foreach (range(1, 60) as $ignored) {
            $this->api('GET', '/billing/none');
            $last = $this->api('GET', '/aliases')->assertOk();
        }
        $this->assertSame('0', $last->headers->get('X-RateLimit-Remaining'));
        $this->api('GET', '/aliases')->assertStatus(429);
        // Pages are not part of it.
        $this->browse('GET', self::PORTAL.'/kutular')->assertOk();
    }

    private function order(Site $site): MailOrder
    {
        return app(MailBilling::class)->createOrder($site, ['package' => 'business', 'period' => 'monthly', 'method' => 'eft', 'billing' => $this->billingDetails()]);
    }

    /**
     * @return list<array<mixed>>
     */
    private function mailcowState(): array
    {
        $cow = $this->mailcow;

        return [$cow->domains, $cow->mailboxes, $cow->passwords, $cow->aliases, $cow->bcc, $cow->syncjobs, $cow->filters, $cow->quarantine, $cow->released, $cow->policies, $cow->spamScores, $cow->appPasswords];
    }

    /**
     * @param  callable(Route): ?string  $path
     * @return list<string>
     */
    private function endpoints(callable $path): array
    {
        $out = [];
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $uri = $path($route);
            if ($uri !== null) {
                $out[] = $route->methods()[0].' '.$uri.' '.json_encode($route->wheres);
            }
        }
        sort($out);

        return $out;
    }
}
