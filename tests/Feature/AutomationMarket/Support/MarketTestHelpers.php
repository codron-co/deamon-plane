<?php

namespace Tests\Feature\AutomationMarket\Support;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Models\AutomationMarketListing;
use App\Models\AutomationMarketSite;
use App\Models\Site;
use App\Models\User;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Testing\TestResponse;

trait MarketTestHelpers
{
    protected function marketSite(string $slug = 'acme', bool $official = false): Site
    {
        $site = Site::factory()->withSecrets()->create([
            'slug' => $slug,
            'name' => ucfirst($slug).' Ltd',
            'status' => SiteStatus::Active,
            'primary_domain' => $slug.'-shop.test',
            'agent_base_url' => 'https://'.$slug.'-shop.test',
        ]);
        if ($official) {
            AutomationMarketSite::query()->updateOrCreate(['site_id' => $site->id])->forceFill(['is_official' => true])->save();
        }

        return $site;
    }

    protected function opsUser(OpsRole $role = OpsRole::Operator): User
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create(['locale' => 'tr']);
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Fiyat düşünce haber ver',
            'summary' => 'Ürün fiyatı %30 düşünce favoriye ekleyenlere yazar.',
            'description' => "İndirim e-postası.\nSaat 09:00 ile 18:00 arasında.",
            'category' => 'marketing',
            'publisher' => 'Acme Mağazacılık',
            'cms_version' => '1.2.145',
            'modules' => ['catalog', 'newsletter'],
            'graph' => $this->graph(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function graph(string $subject = '{{ trigger.product_name }} şimdi %{{ trigger.discount_percent }} indirimde'): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 't1', 'type' => 'trigger', 'key' => 'catalog.product_price_changed', 'label' => 'Fiyat değişti', 'position' => ['x' => 0, 'y' => 0.5]],
                ['id' => 'c1', 'type' => 'condition', 'label' => '%30+ düşüş', 'match' => 'all', 'rules' => [['field' => 'trigger.change_percent', 'op' => 'lte', 'value' => -30]]],
                ['id' => 'a1', 'type' => 'action', 'key' => 'core.send_email', 'label' => 'İndirim e-postası', 'input' => ['to' => '', 'subject' => $subject, 'body' => 'Eski fiyat {{ trigger.old_price }}', 'headers' => (object) []]],
            ],
            'edges' => [
                ['from' => 't1', 'to' => 'c1'],
                ['from' => 'c1', 'to' => 'a1', 'branch' => 'yes'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|string|null  $payload  a string is sent as it is
     */
    protected function market(string $method, string $uri, Site $site, array|string|null $payload = null, ?string $secret = null): TestResponse
    {
        $body = match (true) {
            is_string($payload) => $payload,
            $method === 'GET' => '',
            default => (string) json_encode($payload ?? (object) [], JSON_UNESCAPED_UNICODE),
        };
        $signed = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body);

        return $this->call($method, '/internal/site/v1/automation-market'.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function published(Site $site, array $overrides = []): AutomationMarketListing
    {
        $id = $this->market('POST', '/listings', $site, $this->payload($overrides))->assertStatus(201)->json('data.id');

        return AutomationMarketListing::query()->findOrFail($id);
    }
}
