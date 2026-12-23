<?php

namespace Tests\Feature\Push;

use App\Models\PushCredential;
use App\Models\Site;
use App\Models\SiteMobileApp;
use App\Services\Push\FcmToken;
use App\Support\ControlPlaneAgentSignature;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SitePackages\SitePackageTestCase;

abstract class PushTestCase extends SitePackageTestCase
{
    protected const BUNDLE = 'tr.example.shop';

    protected const APNS = 'https://api.push.apple.com/3/device/';

    protected const FCM = 'https://fcm.googleapis.com/v1/projects/demo-shop/messages:send';

    protected const CONFIGURE = self::AGENT.'/site-app/configure';

    /** @var array<string, string> */
    private static array $pems = [];

    /** A throwaway key made for this run. */
    protected static function pem(string $type = 'prime256v1'): string
    {
        if (! isset(self::$pems[$type])) {
            $config = (string) tempnam(sys_get_temp_dir(), 'ossl');
            file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
            $options = ['config' => $config] + ($type === 'rsa'
                ? ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]
                : ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $type]);
            $key = openssl_pkey_new($options);
            self::assertNotFalse($key);
            openssl_pkey_export($key, $pem, null, $options);
            @unlink($config);
            self::$pems[$type] = $pem;
        }

        return self::$pems[$type];
    }

    /** @return array<string, string> */
    protected static function account(): array
    {
        return [
            'type' => 'service_account',
            'project_id' => 'demo-shop',
            'private_key_id' => '0123456789abcdef0123456789abcdef01239f3a',
            'private_key' => self::pem('rsa'),
            'client_email' => 'push@demo-shop.iam.gserviceaccount.com',
            'client_id' => '1',
            'token_uri' => 'https://evil.example.test/token',
        ];
    }

    protected function apnsCredential(string $environment = 'all', string $keyId = 'ABCDE12345'): PushCredential
    {
        return PushCredential::query()->create([
            'kind' => 'apns', 'label' => 'Apple '.$environment, 'environment' => $environment, 'last4' => substr($keyId, -4),
            'secret' => ['key_id' => $keyId, 'team_id' => 'TEAM123456', 'private_key' => self::pem()],
        ]);
    }

    protected function fcmCredential(): PushCredential
    {
        return PushCredential::query()->create(['kind' => 'fcm', 'label' => 'Google', 'last4' => '9f3a', 'secret' => self::account()]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function register(Site $site, array $attributes = []): SiteMobileApp
    {
        return SiteMobileApp::query()->create($attributes + [
            'site_id' => $site->id,
            'ios_bundle_id' => self::BUNDLE,
            'android_package' => 'tr.example.android',
            'push_enabled' => true,
            'apns_production_credential_id' => $this->apnsCredential('production')->id,
            'fcm_credential_id' => $this->fcmCredential()->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function message(array $extra = []): array
    {
        return array_replace_recursive([
            'purpose' => 'push.send',
            'request_id' => '0f8fad5b-d9cb-469f-a165-70867728950e',
            'platform' => 'ios',
            'environment' => 'production',
            'notification' => ['id' => '42', 'title' => 'Mezat başladı', 'body' => 'Hemen "katılın"', 'url' => '/urunler', 'expires_at' => now()->addHour()->getTimestamp(), 'collapse_id' => 'n-42'],
            'devices' => [self::token('a')],
        ], $extra);
    }

    protected static function token(string $character): string
    {
        return str_repeat($character, 64);
    }

    /** @param  array<string, mixed>|string  $payload */
    protected function cms(string $path, Site $site, array|string $payload, ?string $secret = null): TestResponse
    {
        $body = is_array($payload) ? (string) json_encode($payload) : $payload;
        $signed = ControlPlaneAgentSignature::headers($secret ?? (string) $site->agent_secret_encrypted, $body);

        return $this->call('POST', '/internal/site/v1/push/'.$path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEAMON_TIMESTAMP' => $signed['timestamp'],
            'HTTP_X_DEAMON_NONCE' => $signed['nonce'],
            'HTTP_X_DEAMON_SIGNATURE' => $signed['signature'],
            'HTTP_X_DEAMON_SITE' => $site->id,
        ], $body);
    }

    /** Google gives a token; Apple, FCM and the CMS answer with 200 unless told otherwise. */
    protected function fakePush(mixed $apple = null, mixed $fcm = null): void
    {
        Http::fake([
            FcmToken::ENDPOINT => Http::response(['access_token' => 'fake-google-access', 'expires_in' => 3600]),
            'https://api.push.apple.com/*' => $apple ?? Http::response('', 200),
            'https://api.sandbox.push.apple.com/*' => $apple ?? Http::response('', 200),
            self::FCM => $fcm ?? Http::response(['name' => 'projects/demo-shop/messages/1']),
            self::CONFIGURE => Http::response(['ok' => true]),
        ]);
    }

    protected function sentTo(string $prefix): int
    {
        return Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), $prefix))->count();
    }

    protected function assertRefused(TestResponse $answer, int $status, string $error): void
    {
        $answer->assertStatus($status)->assertJsonPath('ok', false)->assertJsonPath('error', $error);
    }

    protected function assertNoKey(string $text): void
    {
        $secrets = ['PRIVATE KEY', 'fake-google-access', 'ABCDE12345', self::account()['private_key_id'], 'push@demo-shop'];
        foreach ([self::pem(), self::pem('rsa')] as $pem) {
            $secrets[] = substr((string) preg_replace('/-----[^-]+-----|\s/', '', $pem), 40, 40);
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }
}
