<?php

namespace Tests\Feature\Comail;

use App\Enums\OpsRole;
use App\Mcp\McpGuide;
use App\Models\AuditLog;
use App\Models\MailPackage;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\TestCase;

/**
 * Launch steps through MCP: create_site_mailbox (info@, paid package only, the
 * password never leaves mailcow) and set_catch_all, plus the get_site comail block.
 */
class ComailLaunchMailboxTest extends TestCase
{
    use ComailTestHelpers;
    use RefreshDatabase;

    private Site $site;

    private User $user;

    private string $token;

    /** @var list<string> every log line with its context, JSON-encoded */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpComail();

        $starter = MailPackage::query()->where('slug', 'starter')->firstOrFail();
        $this->site = $this->comailSite('acme.test', ['slug' => 'acme', 'name' => 'Acme Ltd', 'mail_package_id' => $starter->id]);
        $this->comailDomain($this->site, 'acme.test');

        $this->user = $this->opsUser(OpsRole::Operator);
        [, $this->token] = McpToken::issue($this->user, 'agent', ['read', 'write']);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logs[] = $event->message.' '.json_encode($event->context);
        });
    }

    public function test_create_site_mailbox_opens_info_and_never_returns_the_password(): void
    {
        $result = $this->tool('create_site_mailbox', ['site' => 'acme']);

        $this->assertFalse($result['isError'], json_encode($result['structuredContent']));
        $out = $result['structuredContent'];
        $this->assertTrue($out['created']);
        $this->assertSame('info@acme.test', $out['mailbox']['address']);
        $this->assertSame('Acme Ltd', $out['mailbox']['name']);
        $this->assertTrue($out['mailbox']['must_change_password']);
        $this->assertArrayNotHasKey('once', $out);
        $this->assertArrayNotHasKey('password', $out);
        $this->assertArrayNotHasKey('password', $out['mailbox']);

        // mailcow got a strong generated password and force_pw_update=1.
        $password = $this->mailcow->passwords['info@acme.test'] ?? '';
        $this->assertSame(16, strlen($password));
        $this->assertSame('1', $this->mailcow->mailboxes['info@acme.test']['attributes']['force_pw_update']);

        // ... and it is nowhere else: the MCP answer, the audit row, the logs.
        $this->assertStringNotContainsString($password, json_encode($result));
        $audit = AuditLog::query()->where('action', 'comail.mailbox_created')->firstOrFail();
        $this->assertSame($this->user->id, $audit->actor_user_id);
        $this->assertSame('ops', $audit->after['source']);
        $this->assertStringNotContainsString($password, json_encode($audit->getAttributes()));
        $this->assertStringNotContainsString($password, implode("\n", $this->logs));
        $this->assertArrayNotHasKey('password', $audit->after);
    }

    public function test_panel_form_post_flashes_no_secret(): void
    {
        $response = $this->actingAs($this->user)
            ->post(route('ops.sites.comail.mailboxes.store', $this->site), ['local_part' => 'satis'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $password = $this->mailcow->passwords['satis@acme.test'] ?? '';
        $this->assertNotSame('', $password);
        $this->assertStringNotContainsString($password, json_encode(session()->all()));
        $this->assertStringContainsString('satis@acme.test', (string) session('status'));
        $response->assertSessionMissing('password');
    }

    public function test_create_site_mailbox_is_idempotent(): void
    {
        $this->tool('create_site_mailbox', ['site' => 'acme']);
        $result = $this->tool('create_site_mailbox', ['site' => 'acme', 'local_part' => 'INFO']);

        $this->assertFalse($result['isError']);
        $this->assertFalse($result['structuredContent']['created']);
        $this->assertSame(1, count(array_filter($this->mailcow->paths(), fn (string $path): bool => $path === '/add/mailbox')));
        $this->assertSame(1, AuditLog::query()->where('action', 'comail.mailbox_created')->count());
    }

    public function test_free_package_gets_no_mailbox(): void
    {
        $this->site->forceFill(['mail_package_id' => null])->save();

        $result = $this->tool('create_site_mailbox', ['site' => 'acme']);
        $this->assertTrue($result['isError']);
        $this->assertSame(422, $result['structuredContent']['http_status'] ?? $result['structuredContent']['data']['http_status'] ?? null);
        $this->assertNotContains('/add/mailbox', $this->mailcow->paths());

        $this->actingAs($this->user)
            ->postJson(route('ops.sites.comail.mailboxes.store', $this->site))
            ->assertStatus(422)
            ->assertJsonPath('error', 'free_package');
        $this->assertTrue(MailPackage::default()->isFree());
    }

    public function test_mailbox_only_on_the_sites_own_domain(): void
    {
        $other = $this->comailSite('other.test', ['slug' => 'other']);
        $this->comailDomain($other, 'other.test');
        foreach ([$this->site, $other] as $member) {
            $member->forceFill(['comail_share_group' => 'grp-acme'])->save();
        }

        $this->actingAs($this->user)
            ->postJson(route('ops.sites.comail.mailboxes.store', $this->site), ['domain' => 'other.test'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_not_owned');
        $this->actingAs($this->user)
            ->postJson(route('ops.sites.comail.mailboxes.store', $this->site), ['domain' => 'nowhere.test'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_not_owned');
        $this->assertNotContains('/add/mailbox', $this->mailcow->paths());
    }

    public function test_viewer_cannot_create_a_mailbox(): void
    {
        $viewer = $this->opsUser(OpsRole::Viewer);
        [, $plain] = McpToken::issue($viewer, 'agent', ['read', 'write']);

        $result = $this->tool('create_site_mailbox', ['site' => 'acme'], $plain);
        $this->assertTrue($result['isError']);
        $this->assertNotContains('/add/mailbox', $this->mailcow->paths());
    }

    public function test_set_catch_all_points_the_domain_to_info(): void
    {
        $this->tool('create_site_mailbox', ['site' => 'acme']);

        $result = $this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'acme.test', 'target' => 'info@acme.test']);
        $this->assertFalse($result['isError'], json_encode($result['structuredContent']));
        $this->assertSame('created', $result['structuredContent']['action']);
        $this->assertSame('info@acme.test', $result['structuredContent']['catch_all']['target']);
        $this->assertTrue($result['structuredContent']['catch_all']['active']);

        $alias = collect($this->mailcow->aliases)->firstWhere('address', '@acme.test');
        $this->assertSame('info@acme.test', $alias['goto']);
        $audit = AuditLog::query()->where('action', 'comail.catch_all_updated')->firstOrFail();
        $this->assertSame($this->user->id, $audit->actor_user_id);

        // Same call again: unchanged; switching off keeps the alias.
        $this->assertSame('unchanged', $this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'acme.test', 'target' => 'info@acme.test'])['structuredContent']['action']);
        $off = $this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'acme.test', 'enabled' => false]);
        $this->assertFalse($off['structuredContent']['catch_all']['active']);
        $this->assertSame(2, AuditLog::query()->where('action', 'comail.catch_all_updated')->count());
    }

    public function test_set_catch_all_refuses_outside_targets_and_foreign_domains(): void
    {
        $this->mailcow->addMailbox('info@acme.test');
        $sibling = $this->comailSite('sister.test', ['slug' => 'sister']);
        $this->comailDomain($sibling, 'sister.test');
        foreach ([$this->site, $sibling] as $member) {
            $member->forceFill(['comail_share_group' => 'grp-acme'])->save();
        }

        $this->assertTrue($this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'acme.test', 'target' => 'owner@gmail.test'])['isError']);
        $this->assertTrue($this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'sister.test', 'target' => 'info@acme.test'])['isError']);
        $this->assertTrue($this->tool('set_catch_all', ['site' => 'acme', 'domain' => 'acme.test'])['isError']);

        $this->actingAs($this->user)
            ->putJson(route('ops.sites.comail.catch-all', $this->site), ['domain' => 'acme.test', 'target' => 'owner@gmail.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'target_not_owned');
        $this->actingAs($this->user)
            ->putJson(route('ops.sites.comail.catch-all', $this->site), ['domain' => 'sister.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_not_owned');

        $this->assertNotContains('/add/alias', $this->mailcow->paths());
    }

    public function test_get_site_shows_the_comail_block(): void
    {
        $this->mailcow->addMailbox('info@acme.test');
        $this->mailcow->addAlias('@acme.test', 'info@acme.test');

        $result = $this->tool('get_site', ['site' => 'acme']);
        $comail = $result['structuredContent']['comail'];

        $this->assertSame('starter', $comail['package']['slug']);
        $this->assertFalse($comail['package']['free']);
        $this->assertSame(1, $comail['mailboxes']);
        $this->assertSame('acme.test', $comail['domains'][0]['domain']);
        $this->assertFalse($comail['domains'][0]['mx_active']);
        $this->assertSame(['target' => 'info@acme.test', 'active' => true, 'external' => false], $comail['domains'][0]['catch_all']);
        $this->assertArrayNotHasKey('error', $comail);
    }

    public function test_get_site_survives_an_unreachable_mailcow(): void
    {
        $this->mailcow->httpStatus = 500;

        $result = $this->tool('get_site', ['site' => 'acme']);

        $this->assertFalse($result['isError']);
        $this->assertArrayHasKey('error', $result['structuredContent']['comail']);
    }

    public function test_get_site_without_comail_reads_nothing_from_mailcow(): void
    {
        $plain = $this->comailSite('plain.test', ['slug' => 'plain']);

        $comail = $this->tool('get_site', ['site' => 'plain'])['structuredContent']['comail'];

        $this->assertSame([], $comail['domains']);
        $this->assertTrue($comail['package']['free']);
        $this->assertSame([], $this->mailcow->calls);
        $this->assertNotNull($plain->id);
    }

    public function test_launch_checklist_and_tools_describe_the_comail_step(): void
    {
        $text = McpGuide::prompt('launch_site', ['domain' => 'acme.test', 'name' => 'Acme'])['messages'][0]['content']['text'];

        $this->assertStringContainsString('create_site_mailbox', $text);
        $this->assertStringContainsString('set_catch_all', $text);
        $this->assertStringContainsString('activate_comail_mx only on my explicit request', $text);

        $tools = collect($this->rpc('tools/list', [])->json('result.tools'))->keyBy('name');
        $this->assertStringContainsString('password is never returned', $tools['create_site_mailbox']['description']);
        $this->assertArrayHasKey('set_catch_all', $tools->all());
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structuredContent: array<string, mixed>}
     */
    private function tool(string $name, array $arguments, ?string $token = null): array
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $token)->assertOk()->json('result');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function rpc(string $method, array $params, ?string $token = null): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? new \stdClass : $params,
        ], ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }
}
