<?php

namespace Tests\Feature\DeamonMcpGateway;

use App\Enums\OpsRole;
use App\Models\DeamonMcpConnection;
use App\Models\DeamonMcpSetting;
use App\Models\McpToken;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class PanelTest extends DeamonMcpGatewayTestCase
{
    public function test_staff_list_and_revoke(): void
    {
        $this->site();
        [$access] = $this->connect();
        $connection = DeamonMcpConnection::query()->sole();

        $this->actingAs($this->user(OpsRole::Viewer))->get('/deamon-mcp')->assertForbidden();

        $operator = $this->user(OpsRole::Operator);
        $this->actingAs($operator)->get('/deamon-mcp')
            ->assertOk()
            ->assertSee('Shop')
            ->assertSee('chatgpt.com')
            ->assertSee('http://localhost/deamon/mcp')
            ->assertDontSee($this->siteAccess(1));

        $this->actingAs($operator)->post('/deamon-mcp/connections/'.$connection->id.'/revoke')
            ->assertRedirect('/deamon-mcp');

        $this->assertSame('revoked', $connection->fresh()->status);
        $this->assertSame('staff_revoked', $connection->fresh()->status_reason);
        $this->rpc($access)->assertUnauthorized();
        Http::assertSent(fn (Request $r): bool => $r->url() === self::SITE.'/oauth/mcp/revoke');
        $this->assertDatabaseHas('audit_logs', ['action' => 'deamon_mcp.revoked', 'actor_user_id' => $operator->id]);
    }

    public function test_settings_are_super_admin_only_and_validated(): void
    {
        $this->actingAs($this->user(OpsRole::Operator))
            ->put('/deamon-mcp/settings', ['public_base_url' => 'https://mcp.codron.co'])
            ->assertForbidden();

        $admin = $this->user(OpsRole::SuperAdmin);
        $this->actingAs($admin)
            ->put('/deamon-mcp/settings', ['public_base_url' => 'https://mcp.codron.co/tamik'])
            ->assertSessionHasErrors('public_base_url');
        $this->actingAs($admin)
            ->put('/deamon-mcp/settings', ['openai_challenge_tokens' => 'deamon=has space'])
            ->assertSessionHasErrors('openai_challenge_tokens');

        $this->actingAs($admin)
            ->put('/deamon-mcp/settings', [
                'public_base_url' => 'https://mcp.codron.co',
                'openai_challenge_tokens' => "abc123\ntamik=xyz",
            ])
            ->assertRedirect('/deamon-mcp');

        $settings = DeamonMcpSetting::current();
        $this->assertSame('https://mcp.codron.co/deamon', $settings->public_base_url);
        $this->assertSame(['deamon' => 'abc123', 'tamik' => 'xyz'], $settings->challengeTokens());
        $this->assertSame('abc123', $this->get('/.well-known/openai-apps-challenge')->assertOk()->getContent());

        $this->actingAs($admin)->get('/deamon-mcp')->assertOk()->assertSee('https://mcp.codron.co/deamon/mcp');
    }

    public function test_plane_mcp_tool_lists_connections_without_tokens(): void
    {
        $this->site();
        $this->connect();
        [, $token] = McpToken::issue($this->user(OpsRole::Operator), 'agent', [McpToken::ABILITY_READ]);

        $result = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'list_deamon_mcp_connections', 'arguments' => ['site' => 'shop']],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->assertFalse($result->json('result.isError'));
        $this->assertSame('shop', $result->json('result.structuredContent.connections.0.site'));
        $this->assertSame('active', $result->json('result.structuredContent.connections.0.status'));
        $this->assertSame('chatgpt.com', $result->json('result.structuredContent.connections.0.app_host'));
        $this->assertStringNotContainsString($this->siteAccess(1), (string) $result->getContent());
    }

    private function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
