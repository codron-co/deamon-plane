<?php

namespace Tests\Feature\DeamonMcpGateway;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GatewayHostRestrictionTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_host_exposes_only_the_plugin_paths(): void
    {
        foreach (['/login', '/', '/sites', '/mcp', '/webhooks/coolify', '/internal/site/v1/package/options', '/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource'] as $path) {
            $this->get('https://mcp.codron.co'.$path)->assertNotFound();
        }

        $this->get('https://mcp.codron.co/.well-known/oauth-authorization-server/deamon')->assertOk();
        $this->get('https://mcp.codron.co/.well-known/oauth-protected-resource/deamon/mcp')->assertOk();
        $this->postJson('https://mcp.codron.co/deamon/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    }

    public function test_other_hosts_are_unaffected(): void
    {
        $this->get('https://plane.codron.co/.well-known/oauth-authorization-server/deamon')->assertOk();
        $this->assertNotSame(404, $this->get('https://plane.codron.co/login')->getStatusCode());
    }
}
