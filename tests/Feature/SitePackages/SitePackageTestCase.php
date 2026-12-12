<?php

namespace Tests\Feature\SitePackages;

use App\Enums\Channel;
use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Models\McpToken;
use App\Models\Site;
use App\Models\SiteAddon;
use App\Models\SiteAgreement;
use App\Models\SitePackage;
use App\Models\User;
use App\Services\SitePackages\SiteAgreementManager;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class SitePackageTestCase extends TestCase
{
    use RefreshDatabase;

    protected const AGENT = 'https://shop.example.test/internal/control/v1';

    protected const ENTITLEMENTS_URL = self::AGENT.'/entitlements';

    protected const MODULES_URL = self::AGENT.'/modules';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function site(array $attributes = []): Site
    {
        return Site::factory()->create($attributes + [
            'slug' => 'shop',
            'name' => 'Shop',
            'primary_domain' => 'shop.example.test',
            'channel' => Channel::Beta,
            'status' => SiteStatus::Active,
            'agent_base_url' => 'https://shop.example.test',
            'agent_secret_encrypted' => 'test-agent-secret-not-real',
        ]);
    }

    protected function user(OpsRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    protected function package(string $slug): SitePackage
    {
        return SitePackage::query()->where('slug', $slug)->firstOrFail();
    }

    protected function addon(string $slug): SiteAddon
    {
        return SiteAddon::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    protected function agree(Site $site, string $package = 'kurumsal', array $terms = []): SiteAgreement
    {
        return app(SiteAgreementManager::class)->save($site, $this->package($package), $terms, null, null);
    }

    /** A CMS that keeps what it is sent and answers like the contract says. */
    protected function fakeCms(): void
    {
        Http::fake([
            self::ENTITLEMENTS_URL => fn (Request $request) => Http::response([
                'ok' => true,
                'entitlements' => ['assigned' => true, 'revision' => $request->data()['revision'] ?? 0],
            ]),
        ]);
    }

    /**
     * Bodies sent to the entitlements endpoint.
     *
     * @return list<array<string, mixed>>
     */
    protected function pushes(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === self::ENTITLEMENTS_URL && $request->method() === 'POST')
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true))
            ->values()->all();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $abilities
     * @return array<string, mixed>
     */
    protected function mcp(User $user, string $name, array $arguments = [], array $abilities = ['read', 'write']): array
    {
        [, $plain] = McpToken::issue($user, 'agent', $abilities);

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ], ['Authorization' => 'Bearer '.$plain])->json('result');
    }
}
