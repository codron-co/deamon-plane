<?php

namespace Tests\Feature\SiteOrders;

use App\Enums\OpsRole;
use App\Enums\SiteStatus;
use App\Http\Middleware\VerifySiteOrderWebhook;
use App\Models\CoolifyConnection;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SiteAgreement;
use App\Models\SiteOrder;
use App\Models\SiteOrderSetting;
use App\Models\SitePackage;
use App\Models\Theme;
use App\Models\User;
use App\Services\SitePackages\SiteAgreementManager;
use App\Support\ControlPlaneAgentSignature;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class SiteOrderTestCase extends TestCase
{
    use RefreshDatabase;

    protected const SECRET = 'test-webhook-secret-of-the-shop-not-real';

    protected SitePackage $basic;

    protected Theme $starter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Http::preventStrayRequests();
        $this->travelTo('2027-01-10 10:00:00');

        $this->basic = SitePackage::query()->create([
            'name' => 'Site Oluşturucu', 'slug' => 'site-olusturucu', 'all_modules' => false, 'modules' => ['blog'],
            'price_monthly' => '349.00', 'price_yearly' => '3490.00', 'currency' => 'TRY', 'is_active' => true, 'is_internal' => true, 'sort' => 1,
        ]);
        $this->starter = Theme::factory()->create(['theme_id' => 'baslangic', 'name' => 'Başlangıç']);
        PlatformMailSetting::query()->create([
            'enabled' => true, 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'plane@example.test', 'password' => 'not-real', 'from_address' => 'plane@example.test', 'from_name' => 'Plane',
        ]);
        $this->settings();
    }

    /** @param  array<string, mixed>  $values */
    protected function settings(array $values = []): SiteOrderSetting
    {
        $settings = SiteOrderSetting::current();
        $settings->fill($values + ($settings->exists ? [] : [
            'enabled' => true, 'webhook_secret' => self::SECRET, 'starter_theme_id' => 'baslangic',
            'package_ids' => [$this->basic->id], 'support_email' => 'destek@example.test',
        ]))->save();

        return $settings;
    }

    protected function user(OpsRole $role = OpsRole::SuperAdmin): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /** @return array<string, mixed> */
    protected function body(array $changes = []): array
    {
        return array_replace_recursive([
            'event' => 'order.paid', 'order_no' => 'SH-1001', 'payment_no' => 'PAY-1', 'package' => 'site-olusturucu',
            'period' => 'monthly', 'amount' => '418.80', 'currency' => 'TRY',
            'customer' => ['name' => 'Ayşe Örnek', 'email' => 'ayse@example.test', 'phone' => '+90 555 000 00 00'],
            'site' => ['name' => 'Ayşe Çiçekçilik', 'subdomain' => 'ayse-cicek'],
        ], $changes);
    }

    /** @return array<string, mixed> */
    protected function renewal(array $changes = []): array
    {
        return $changes + ['event' => 'order.renewed', 'order_no' => 'SH-1001', 'payment_no' => 'PAY-2', 'period' => 'monthly', 'amount' => '418.80', 'currency' => 'TRY'];
    }

    protected function hook(array $body, ?string $secret = self::SECRET, ?int $time = null, ?string $nonce = null, ?array $sent = null): TestResponse
    {
        $raw = (string) json_encode($body);
        $time = (string) ($time ?? now()->timestamp);
        $nonce ??= (string) Str::uuid();

        return $this->call('POST', '/webhooks/site-orders', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            VerifySiteOrderWebhook::HEADER_TIMESTAMP => $time,
            VerifySiteOrderWebhook::HEADER_NONCE => $nonce,
            VerifySiteOrderWebhook::HEADER_SIGNATURE => ControlPlaneAgentSignature::sign((string) $secret, $time, $nonce, $raw),
        ]), $sent === null ? $raw : (string) json_encode($sent));
    }

    /** An order as the webhook records it; nothing is built yet. */
    protected function order(array $changes = []): SiteOrder
    {
        Queue::fake();
        $this->hook($this->body($changes))->assertCreated();

        return SiteOrder::query()->latest('id')->firstOrFail();
    }

    /** A delivered order with a running site; its first period ends 2027-02-10 10:00. */
    protected function delivered(SiteStatus $status = SiteStatus::Active): SiteOrder
    {
        $order = $this->order();
        $connection = CoolifyConnection::query()->first() ?? CoolifyConnection::factory()->create(['base_url' => 'https://coolify.example', 'api_token' => 'token-not-real']);
        $site = Site::factory()->create([
            'slug' => $order->label, 'name' => $order->site_name, 'primary_domain' => $order->host, 'status' => $status,
            'coolify_connection_id' => $connection->id, 'coolify_app_uuid' => 'app-1',
        ]);
        app(SiteAgreementManager::class)->save($site, $this->basic, ['mode' => SiteAgreement::MODE_ENFORCE, 'period' => 'monthly', 'ends_at' => '2027-02-10'], null, null);
        $order->fill([
            'site_id' => $site->id, 'status' => SiteOrder::ACTIVE, 'launched_at' => now(),
            'steps' => array_fill_keys(SiteOrder::STEPS, ['state' => 'done']),
        ])->save();

        return $order->refresh();
    }
}
