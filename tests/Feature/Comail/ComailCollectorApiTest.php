<?php

namespace Tests\Feature\Comail;

use App\Models\AuditLog;
use App\Models\MailPackage;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Comail\Support\ComailTestHelpers;
use Tests\TestCase;

/**
 * CMS "Toplayıcı" API (`/internal/site/v1/comail/collector*`): catch-all and
 * outgoing copies (sender BCC maps), targets only the site's own mailboxes.
 */
class ComailCollectorApiTest extends TestCase
{
    use ComailTestHelpers;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpComail();

        $starter = MailPackage::query()->where('slug', 'starter')->firstOrFail();
        $this->site = $this->comailSite('acme.test', ['slug' => 'acme', 'mail_package_id' => $starter->id]);
        $this->comailDomain($this->site, 'acme.test');
        $this->mailcow->addMailbox('info@acme.test');
        $this->mailcow->addMailbox('ali@acme.test');
    }

    // ── GET /collector ──────────────────────────────────────────────────

    public function test_collector_lists_domains_copies_and_own_mailboxes(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');
        $this->mailcow->addMailbox('boss@other.test');

        $this->mailcow->addAlias('@acme.test', 'info@acme.test');
        $this->addBcc('ali@acme.test', 'info@acme.test', 'sender', 1);
        $this->addBcc('ali@acme.test', 'info@acme.test', 'rcpt', 1);
        $this->addBcc('boss@other.test', 'info@acme.test', 'sender', 1);

        $this->signed('GET', '/collector', $this->site)
            ->assertOk()
            ->assertJsonPath('domains.0.domain', 'acme.test')
            ->assertJsonPath('domains.0.owned', true)
            ->assertJsonPath('domains.0.catch_all.target', 'info@acme.test')
            ->assertJsonPath('domains.0.catch_all.active', true)
            ->assertJsonPath('domains.0.catch_all.external', false)
            ->assertJsonCount(1, 'domains')
            ->assertJsonCount(1, 'copies')
            ->assertJsonPath('copies.0.mailbox', 'ali@acme.test')
            ->assertJsonPath('copies.0.target', 'info@acme.test')
            ->assertJsonPath('copies.0.active', true)
            ->assertJsonPath('mailboxes', ['ali@acme.test', 'info@acme.test']);
    }

    public function test_collector_without_catch_all_answers_nulls(): void
    {
        $response = $this->signed('GET', '/collector', $this->site)->assertOk();

        $this->assertSame(['id' => null, 'target' => null, 'active' => false, 'external' => false], $response->json('domains.0.catch_all'));
        $this->assertSame([], $response->json('copies'));
    }

    // ── PUT /collector/catch-all ────────────────────────────────────────

    public function test_catch_all_is_created_into_an_own_mailbox_and_audited(): void
    {
        $response = $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('catch_all.target', 'info@acme.test')
            ->assertJsonPath('catch_all.active', true)
            ->assertJsonPath('catch_all.external', false);

        $this->assertNotNull($response->json('catch_all.id'));
        $alias = $this->catchAlias('acme.test');
        $this->assertSame('info@acme.test', $alias['goto']);
        $this->assertSame(1, (int) $alias['active']);

        $audit = AuditLog::query()->where('action', 'comail.catch_all_updated')->firstOrFail();
        $this->assertSame('created', $audit->after['action']);
        $this->assertSame('cms', $audit->after['source']);
        $this->assertNull($audit->actor_user_id);
    }

    public function test_catch_all_to_an_outside_or_foreign_mailbox_is_refused(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');
        $this->mailcow->addMailbox('boss@other.test');

        foreach (['someone@gmail.test', 'boss@other.test', 'missing@acme.test'] as $target) {
            $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => $target, 'enabled' => true])
                ->assertStatus(422)
                ->assertJsonPath('error', 'target_not_owned');
        }
        $this->assertNull($this->catchAlias('acme.test'));
    }

    public function test_catch_all_on_a_foreign_domain_is_refused(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');

        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'other.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_not_owned');
    }

    public function test_catch_all_validation_and_disabled_no_op(): void
    {
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'info@acme.test'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');

        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');

        $before = count($this->mailcow->calls);
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => null, 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('catch_all.id', null);
        $this->assertNotContains('/add/alias', array_slice(array_column($this->mailcow->calls, 'path'), $before));
        $this->assertSame(0, AuditLog::query()->where('action', 'comail.catch_all_updated')->count());
    }

    public function test_catch_all_counts_against_the_alias_limit(): void
    {
        MailPackage::query()->where('slug', 'starter')->update(['alias_limit' => 1]);
        $this->mailcow->addAlias('sales@acme.test', 'info@acme.test');

        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'limit_alias');
    }

    public function test_catch_all_can_be_retargeted_and_switched_off(): void
    {
        $this->mailcow->addAlias('@acme.test', 'info@acme.test');

        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'ali@acme.test', 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('catch_all.target', 'ali@acme.test')
            ->assertJsonPath('catch_all.active', false);

        $alias = $this->catchAlias('acme.test');
        $this->assertSame('ali@acme.test', $alias['goto']);
        $this->assertSame(0, (int) $alias['active']);
        $this->assertSame(['target' => 'info@acme.test', 'active' => true], AuditLog::query()->where('action', 'comail.catch_all_updated')->firstOrFail()->after['before']);
    }

    public function test_an_older_outside_catch_all_is_kept_and_can_be_switched(): void
    {
        $this->mailcow->addAlias('@acme.test', 'owner@gmail.test');

        $this->signed('GET', '/collector', $this->site)
            ->assertOk()
            ->assertJsonPath('domains.0.catch_all.target', 'owner@gmail.test')
            ->assertJsonPath('domains.0.catch_all.external', true);

        // Only the switch: allowed, also with the same outside target repeated.
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'owner@gmail.test', 'enabled' => false])
            ->assertOk()
            ->assertJsonPath('catch_all.active', false)
            ->assertJsonPath('catch_all.external', true);
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('catch_all.active', true);
        $this->assertSame('owner@gmail.test', $this->catchAlias('acme.test')['goto']);

        // A different outside target is refused; an own mailbox is accepted.
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'new@gmail.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'target_not_owned');
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('catch_all.external', false);
    }

    // ── Share group ─────────────────────────────────────────────────────

    public function test_share_group_catch_all_only_for_the_domain_owner(): void
    {
        $sibling = $this->comailSite('sister.test');
        $this->comailDomain($sibling, 'sister.test');
        $this->mailcow->addMailbox('info@sister.test');
        foreach ([$this->site, $sibling] as $member) {
            $member->forceFill(['comail_share_group' => 'grp-acme'])->save();
        }

        $this->signed('GET', '/collector', $this->site)
            ->assertOk()
            ->assertJsonPath('domains.1.domain', 'sister.test')
            ->assertJsonPath('domains.1.owned', false)
            ->assertJsonPath('mailboxes', ['ali@acme.test', 'info@acme.test', 'info@sister.test']);

        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'sister.test', 'target' => 'info@acme.test', 'enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'domain_not_owned');

        // Own domain into a group mailbox: the company's own box.
        $this->signed('PUT', '/collector/catch-all', $this->site, ['domain' => 'acme.test', 'target' => 'info@sister.test', 'enabled' => true])
            ->assertOk()
            ->assertJsonPath('catch_all.external', false);

        // A copy of a group mailbox is the site's own too.
        $this->signed('POST', '/collector/copies', $sibling, ['mailbox' => 'ali@acme.test', 'target' => 'info@sister.test'])
            ->assertCreated();
    }

    // ── Copies ──────────────────────────────────────────────────────────

    public function test_copy_is_created_active_and_audited(): void
    {
        $response = $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'info@acme.test'])
            ->assertCreated()
            ->assertJsonPath('copy.mailbox', 'ali@acme.test')
            ->assertJsonPath('copy.target', 'info@acme.test')
            ->assertJsonPath('copy.active', true);

        $id = (int) $response->json('copy.id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame(['local_dest' => 'ali@acme.test', 'bcc_dest' => 'info@acme.test', 'active' => 1, 'type' => 'sender'], array_intersect_key($this->mailcow->bcc[$id], array_flip(['local_dest', 'bcc_dest', 'active', 'type'])));

        $add = collect($this->mailcow->calls)->firstWhere('path', '/add/bcc');
        $this->assertSame(1, $add['body']['active']);

        $audit = AuditLog::query()->where('action', 'comail.copy_created')->firstOrFail();
        $this->assertSame('ali@acme.test', $audit->after['mailbox']);
        $this->assertSame('cms', $audit->after['source']);
    }

    public function test_copy_rules(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');
        $this->mailcow->addMailbox('boss@other.test');

        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'spy@gmail.test'])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');
        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'boss@other.test'])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');
        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'boss@other.test', 'target' => 'info@acme.test'])
            ->assertStatus(422)->assertJsonPath('error', 'mailbox_not_owned');
        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'ali@acme.test'])
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test'])
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed');
        $this->assertSame([], $this->mailcow->bcc);

        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'info@acme.test'])->assertCreated();
        $this->signed('POST', '/collector/copies', $this->site, ['mailbox' => 'ali@acme.test', 'target' => 'info@acme.test'])
            ->assertStatus(409)->assertJsonPath('error', 'copy_exists');
    }

    public function test_copy_can_be_switched_retargeted_and_deleted(): void
    {
        $this->mailcow->addMailbox('boss@acme.test');
        $id = $this->addBcc('ali@acme.test', 'info@acme.test', 'sender', 1);

        $this->signed('PATCH', '/collector/copies/'.$id, $this->site, ['active' => false])
            ->assertOk()
            ->assertJsonPath('copy.active', false)
            ->assertJsonPath('copy.target', 'info@acme.test');
        $this->assertSame(0, (int) $this->mailcow->bcc[$id]['active']);

        $this->signed('PATCH', '/collector/copies/'.$id, $this->site, ['target' => 'spy@gmail.test'])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');
        $this->signed('PATCH', '/collector/copies/'.$id, $this->site, ['target' => 'ali@acme.test'])
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed');

        $this->signed('PATCH', '/collector/copies/'.$id, $this->site, ['target' => 'boss@acme.test', 'active' => true])
            ->assertOk()
            ->assertJsonPath('copy.target', 'boss@acme.test')
            ->assertJsonPath('copy.active', true)
            ->assertJsonPath('copy.mailbox', 'ali@acme.test');
        $this->assertSame(['target', 'active'], AuditLog::query()->where('action', 'comail.copy_updated')->latest('id')->firstOrFail()->after['changed']);

        $this->signed('DELETE', '/collector/copies/'.$id, $this->site)->assertNoContent();
        $this->assertArrayNotHasKey($id, $this->mailcow->bcc);
        $this->assertTrue(AuditLog::query()->where('action', 'comail.copy_deleted')->exists());
    }

    public function test_another_sites_copy_cannot_be_touched(): void
    {
        $other = $this->comailSite('other.test');
        $this->comailDomain($other, 'other.test');
        $this->mailcow->addMailbox('boss@other.test');
        $this->mailcow->addMailbox('cfo@other.test');
        $id = $this->addBcc('boss@other.test', 'cfo@other.test', 'sender', 1);

        $this->signed('PATCH', '/collector/copies/'.$id, $this->site, ['active' => false])
            ->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->signed('DELETE', '/collector/copies/'.$id, $this->site)->assertNotFound();
        $this->signed('PATCH', '/collector/copies/abc', $this->site, ['active' => false])->assertNotFound();

        $this->assertSame(1, (int) $this->mailcow->bcc[$id]['active']);
        $this->assertSame(3, AuditLog::query()->where('action', 'comail.access_denied')->where('subject_id', $this->site->id)->count());
    }

    // ── Old alias routes: catch-all targets ─────────────────────────────

    public function test_alias_route_catch_all_needs_an_own_target_but_forwards_do_not(): void
    {
        $this->signed('POST', '/aliases', $this->site, ['address' => '@acme.test', 'goto' => ['owner@gmail.test']])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');
        $this->signed('POST', '/aliases', $this->site, ['address' => '@acme.test', 'goto' => ['info@acme.test', 'owner@gmail.test']])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');

        // A normal forward to an outside address is unchanged.
        $this->signed('POST', '/aliases', $this->site, ['address' => 'sales@acme.test', 'goto' => ['owner@gmail.test']])
            ->assertCreated()->assertJsonPath('kind', 'alias');

        $this->signed('POST', '/aliases', $this->site, ['address' => '@acme.test', 'goto' => ['info@acme.test']])
            ->assertCreated()->assertJsonPath('kind', 'catchall');
    }

    public function test_alias_route_keeps_an_older_outside_catch_all_switchable(): void
    {
        $this->mailcow->addAlias('@acme.test', 'owner@gmail.test');
        $id = (int) $this->catchAlias('acme.test')['id'];

        $this->signed('PATCH', '/aliases/'.$id, $this->site, ['active' => false])->assertOk()->assertJsonPath('active', false);
        $this->signed('PATCH', '/aliases/'.$id, $this->site, ['goto' => ['owner@gmail.test'], 'active' => true])->assertOk()->assertJsonPath('active', true);
        $this->signed('PATCH', '/aliases/'.$id, $this->site, ['goto' => ['new@gmail.test']])
            ->assertStatus(422)->assertJsonPath('error', 'target_not_owned');
        $this->signed('PATCH', '/aliases/'.$id, $this->site, ['goto' => ['info@acme.test']])
            ->assertOk()->assertJsonPath('goto', ['info@acme.test']);

        // An outside target on a normal forward still changes freely.
        $this->mailcow->addAlias('sales@acme.test', 'owner@gmail.test');
        $forward = collect($this->mailcow->aliases)->firstWhere('address', 'sales@acme.test');
        $this->signed('PATCH', '/aliases/'.$forward['id'], $this->site, ['goto' => ['other@gmail.test']])->assertOk();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    private function catchAlias(string $domain): ?array
    {
        return collect($this->mailcow->aliases)->firstWhere('address', '@'.$domain);
    }

    private function addBcc(string $local, string $target, string $type, int $active): int
    {
        $id = 900 + count($this->mailcow->bcc);
        $this->mailcow->bcc[$id] = [
            'id' => $id,
            'local_dest' => $local,
            'bcc_dest' => $target,
            'active' => $active,
            'type' => $type,
            'domain' => substr((string) strrchr($local, '@'), 1),
        ];

        return $id;
    }
}
