<?php

namespace Tests\Feature\SitePackages;

use App\Models\BillingSetting;
use App\Models\PlatformMailSetting;
use App\Models\Site;
use App\Models\SitePackageRequest;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

abstract class SitePackageRequestTestCase extends SitePackageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    /**
     * A signed call of the CMS.
     *
     * @param  array<string, mixed>|string|null  $payload  a string is sent as it is
     */
    protected function cms(string $method, string $uri, Site $site, array|string|null $payload = null, ?string $secret = null): TestResponse
    {
        $body = match (true) {
            is_string($payload) => $payload,
            $method === 'GET' => '',
            default => (string) json_encode($payload ?? (object) [], JSON_UNESCAPED_UNICODE),
        };
        $signed = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body);

        return $this->call($method, '/internal/site/v1/package'.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    /**
     * @param  array<string, int>  $addons  slug => quantity
     * @param  array<string, mixed>  $extra
     */
    protected function ask(Site $site, ?string $package = 'kurumsal-plus', array $addons = [], string $period = 'monthly', array $extra = []): SitePackageRequest
    {
        $id = $this->cms('POST', '/requests', $site, $this->wish($package, $addons, $period, $extra))->assertCreated()->json('request.id');

        return SitePackageRequest::query()->findOrFail($id);
    }

    /**
     * @param  array<string, int>  $addons
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function wish(?string $package = 'kurumsal-plus', array $addons = [], string $period = 'monthly', array $extra = []): array
    {
        return $extra + [
            'package' => $package,
            'addons' => array_map(static fn (string $slug, int $quantity): array => ['slug' => $slug, 'quantity' => $quantity], array_keys($addons), $addons),
            'period' => $period,
            'note' => null,
            'contact_name' => null,
            'contact_phone' => null,
        ];
    }

    protected function sendReceipt(Site $site, string $id, string $bytes, string $filename = 'dekont.pdf', string $mime = 'application/pdf'): TestResponse
    {
        return $this->cms('POST', '/requests/'.$id.'/receipt', $site, ['filename' => $filename, 'mime' => $mime, 'content_base64' => base64_encode($bytes)]);
    }

    protected function pdf(string $text = 'dekont'): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Title (".$text.") >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    protected function prices(): void
    {
        $this->package('kurumsal')->update(['price_monthly' => '1000.00', 'price_yearly' => '10000.00']);
        $this->package('kurumsal-plus')->update(['price_monthly' => '2000.00', 'price_yearly' => '20000.00']);
        $this->addon('ek-dil')->update(['price_monthly' => '150.50', 'price_yearly' => '1500.00']);
    }

    /** A made-up account; the number is not a valid IBAN. */
    protected function eft(bool $enabled = true): void
    {
        BillingSetting::current()->forceFill([
            'eft_enabled' => $enabled,
            'bank_name' => 'Örnek Bank',
            'account_holder' => 'Örnek Ltd.',
            'iban' => 'TR000000000000000000000000',
        ])->save();
    }

    protected function mailReady(): void
    {
        PlatformMailSetting::query()->create([
            'enabled' => true, 'host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'mailer@example.test', 'password' => 'test-password',
            'from_address' => 'noreply@example.test', 'from_name' => 'Deamon Plane',
            'default_admin_recipient' => 'ops@example.test', 'notifications' => [],
        ]);
    }
}
