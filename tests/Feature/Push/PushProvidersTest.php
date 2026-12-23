<?php

namespace Tests\Feature\Push;

use App\Services\Push\ApnsGateway;
use App\Services\Push\ApnsKey;
use App\Services\Push\ApnsToken;
use App\Services\Push\FcmAccount;
use App\Services\Push\FcmToken;
use App\Services\Push\PushMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class PushProvidersTest extends PushTestCase
{
    private function key(): ApnsKey
    {
        return ApnsKey::from('ABCDE12345', 'TEAM123456', self::pem()) ?? $this->fail('key');
    }

    /** @return array<string, mixed> */
    private static function part(string $jwt, int $index): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $jwt)[$index], '-_', '+/')), true);
    }

    public function test_apple_jwt_has_the_claims_and_a_valid_es256_signature(): void
    {
        $this->freezeSecond();
        $key = $this->key();
        // Leading zeros of the signature differ every time: the conversion is tried on many.
        for ($i = 0; $i < 60; $i++) {
            Cache::flush();
            $jwt = app(ApnsToken::class)->for($key);
            [$head, $claims, $signature] = explode('.', $jwt);
            $raw = base64_decode(strtr($signature, '-_', '+/'));
            $this->assertSame(64, strlen($raw));
            $integer = static function (string $value): string {
                $value = ltrim($value, "\0");
                $value = $value === '' || ord($value[0]) > 0x7F ? "\0".$value : $value;

                return "\x02".chr(strlen($value)).$value;
            };
            $body = $integer(substr($raw, 0, 32)).$integer(substr($raw, 32));
            $public = openssl_pkey_get_details($key->privateKey())['key'];
            $this->assertSame(1, openssl_verify($head.'.'.$claims, "\x30".chr(strlen($body)).$body, $public, OPENSSL_ALGO_SHA256));
        }
        $this->assertSame(['alg' => 'ES256', 'kid' => 'ABCDE12345'], self::part($jwt, 0));
        $this->assertSame(['iss' => 'TEAM123456', 'iat' => now()->getTimestamp()], self::part($jwt, 1));
    }

    public function test_apple_jwt_is_reused_then_renewed_within_the_limits_of_apple(): void
    {
        $key = $this->key();
        $token = app(ApnsToken::class);
        $first = $token->for($key);
        $this->assertStringNotContainsString($first, (string) json_encode(Cache::get('push:apns:'.$key->fingerprint())));

        $this->travel(19)->minutes();
        $token->expire($key);
        $this->assertSame($first, $token->for($key));
        $this->travel(25)->minutes();
        $this->assertSame($first, $token->for($key));
        $this->travel(2)->minutes();
        $second = $token->for($key);
        $this->assertNotSame($first, $second);
        $this->travel(21)->minutes();
        $token->expire($key);
        $this->assertNotSame($second, $token->for($key));
    }

    public function test_apple_request_is_the_one_the_site_used_to_send(): void
    {
        $this->fakePush();
        $site = $this->site();
        $this->register($site, ['apns_sandbox_credential_id' => $this->apnsCredential('sandbox')->id]);
        $expires = now()->addHour()->getTimestamp();

        $this->cms('send', $site, $this->message(['environment' => 'sandbox', 'notification' => ['collapse_id' => 'auctions']]))->assertOk();

        Http::assertSent(function (Request $request) use ($expires): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://api.sandbox.push.apple.com/3/device/'.self::token('a'), $request->url());
            $this->assertSame('{"aps":{"alert":{"title":"Mezat başladı","body":"Hemen \"katılın\""},"sound":"default"},"url":"/urunler","nid":42}', $request->body());
            foreach (['apns-topic' => self::BUNDLE, 'apns-push-type' => 'alert', 'apns-priority' => '10', 'apns-expiration' => (string) $expires, 'apns-collapse-id' => 'auctions', 'Content-Type' => 'application/json'] as $name => $value) {
                $this->assertSame([$value], $request->header($name));
            }
            $this->assertStringStartsWith('bearer ', $request->header('authorization')[0]);

            return true;
        });
        $this->assertLessThan(4096, strlen(ApnsGateway::payload(new PushMessage(PHP_INT_MAX, str_repeat('😀', 50), str_repeat('😀', 150), '/'.str_repeat('a', 499), 1, 'n-1'))));
    }

    /** @return array<string, array{int, string, string, int|null}> */
    public static function appleAnswers(): array
    {
        return [
            'unregistered' => [410, 'Unregistered', 'gone', null],
            'expired token' => [410, 'ExpiredToken', 'gone', null],
            'bad token' => [400, 'BadDeviceToken', 'gone', null],
            'other app' => [400, 'DeviceTokenNotForTopic', 'failed', null],
            'app id' => [400, 'BadTopic', 'misconfigured', null],
            'key refused' => [403, 'InvalidProviderToken', 'misconfigured', null],
            'key of another environment' => [403, 'BadEnvironmentKeyIdInToken', 'misconfigured', null],
            'old jwt' => [403, 'ExpiredProviderToken', 'retry', 1],
            'too many' => [429, 'TooManyRequests', 'retry', 1],
            'server' => [500, 'InternalServerError', 'retry', 15],
            'shutdown' => [503, 'Shutdown', 'retry', 15],
        ];
    }

    #[DataProvider('appleAnswers')]
    public function test_apple_answers(int $status, string $reason, string $expected, ?int $retry): void
    {
        $this->fakePush(Http::response(['reason' => $reason], $status));
        $site = $this->site();
        $this->register($site);
        $this->cms('send', $site, $this->message())->assertOk()
            ->assertJsonPath('results.0', ['i' => 0, 'status' => $expected, 'reason' => $reason, 'gone_since' => null, 'retry_after' => $retry]);
    }

    public function test_google_request_and_shared_access_token(): void
    {
        $this->freezeSecond();
        $this->fakePush();
        $site = $this->site();
        $this->register($site);
        $token = 'fcm_Token-1:'.str_repeat('x', 100);
        $this->cms('send', $site, $this->message(['platform' => 'android', 'devices' => [$token]]))->assertOk()->assertJsonPath('results.0.status', 'sent');
        $this->cms('send', $site, $this->message(['platform' => 'android', 'devices' => [$token], 'request_id' => '1f8fad5b-d9cb-469f-a165-70867728950e']))->assertOk();

        // The address in the key file is not used.
        $this->assertSame(1, $this->sentTo(FcmToken::ENDPOINT));
        $this->assertSame(0, $this->sentTo('https://evil.example.test'));
        $assertion = Http::recorded(fn (Request $request): bool => $request->url() === FcmToken::ENDPOINT)[0][0]->data()['assertion'];
        [$head, $claims, $signature] = explode('.', $assertion);
        $account = FcmAccount::from(self::account());
        $this->assertSame(1, openssl_verify($head.'.'.$claims, (string) base64_decode(strtr($signature, '-_', '+/')), openssl_pkey_get_details($account->privateKey())['key'], OPENSSL_ALGO_SHA256));
        $this->assertSame([
            'iss' => 'push@demo-shop.iam.gserviceaccount.com', 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => FcmToken::ENDPOINT, 'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + 3600,
        ], self::part($assertion, 1));
        $this->assertStringNotContainsString('fake-google-access', (string) json_encode(Cache::get('push:fcm:'.$account->fingerprint())));

        $sent = Http::recorded(fn (Request $request): bool => $request->url() === self::FCM)[1][0];
        $this->assertSame(['Bearer fake-google-access'], $sent->header('Authorization'));
        $this->assertSame(['message' => [
            'token' => $token,
            'notification' => ['title' => 'Mezat başladı', 'body' => 'Hemen "katılın"'],
            'data' => ['url' => '/urunler', 'nid' => '42'],
            'android' => ['priority' => 'HIGH', 'ttl' => '3600s', 'restricted_package_name' => 'tr.example.android', 'notification' => ['sound' => 'default', 'tag' => 'n-42']],
        ]], $sent->data());
    }

    /** @return array<string, mixed> */
    private static function google(int $code, string $status, ?string $fcm = null, string $message = 'x', ?string $violation = null): array
    {
        return [$code, ['error' => ['code' => $code, 'message' => $message, 'status' => $status, 'details' => array_values(array_filter([
            $fcm === null ? null : ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $fcm],
            $violation === null ? null : ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => $violation, 'description' => $message]]],
        ]))]]];
    }

    /** @return array<string, array{array<string, mixed>, string, string}> last: status when another device got the message */
    public static function googleAnswers(): array
    {
        return [
            'unregistered' => [self::google(404, 'NOT_FOUND', 'UNREGISTERED'), 'gone', 'gone'],
            'unknown project' => [self::google(404, 'NOT_FOUND'), 'misconfigured', 'failed'],
            'token of another project' => [self::google(403, 'PERMISSION_DENIED', 'SENDER_ID_MISMATCH'), 'misconfigured', 'failed'],
            'no permission' => [self::google(403, 'PERMISSION_DENIED'), 'misconfigured', 'failed'],
            'access withdrawn' => [self::google(401, 'UNAUTHENTICATED'), 'retry', 'retry'],
            'quota' => [self::google(429, 'RESOURCE_EXHAUSTED', 'QUOTA_EXCEEDED'), 'retry', 'retry'],
            'unavailable' => [self::google(503, 'UNAVAILABLE', 'UNAVAILABLE'), 'retry', 'retry'],
            'internal' => [self::google(500, 'INTERNAL', 'INTERNAL'), 'retry', 'retry'],
            'bad token' => [self::google(400, 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'The registration token is not a valid FCM registration token'), 'gone', 'gone'],
            'bad token by field' => [self::google(400, 'INVALID_ARGUMENT', null, 'Invalid registration token', 'message.token'), 'gone', 'gone'],
            'bad request' => [self::google(400, 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'Invalid value', 'message.android.ttl'), 'failed', 'gone'],
            'wrong package' => [self::google(400, 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'The registration token does not match the restricted package name'), 'misconfigured', 'gone'],
        ];
    }

    /** @param  array{int, array<string, mixed>}  $answer */
    #[DataProvider('googleAnswers')]
    public function test_google_answers(array $answer, string $alone, string $besideASuccess): void
    {
        [$status, $body] = $answer;
        $good = str_repeat('g', 64);
        $this->fakePush(null, fn (Request $request) => $request->data()['message']['token'] === $good ? Http::response(['name' => 'x']) : Http::response($body, $status));
        $site = $this->site();
        $this->register($site);

        $first = $this->cms('send', $site, $this->message(['platform' => 'android', 'devices' => [self::token('b')]]))->assertOk();
        $this->assertSame($alone, $first->json('results.0.status'));
        $both = $this->cms('send', $site, $this->message(['platform' => 'android', 'devices' => [self::token('b'), $good], 'request_id' => '1f8fad5b-d9cb-469f-a165-70867728950e']))->assertOk();
        $this->assertSame([$besideASuccess, 'sent'], array_column($both->json('results'), 'status'));
        // A withdrawn access token is not used again.
        $this->assertSame($body['error']['status'] === 'UNAUTHENTICATED' ? 2 : 1, $this->sentTo(FcmToken::ENDPOINT));
    }

    public function test_google_access_token_problems(): void
    {
        $site = $this->site();
        $this->register($site);
        $answers = Http::sequence()
            ->push(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400)
            ->push('', 503)
            ->pushFailedConnection();
        Http::fake([FcmToken::ENDPOINT => $answers]);

        $results = [];
        foreach (['1', '2', '3'] as $first) {
            $results[] = $this->cms('send', $site, $this->message(['platform' => 'android', 'request_id' => $first.'f8fad5b-d9cb-469f-a165-70867728950e']))->assertOk()->json('results.0');
        }
        $this->assertSame([['misconfigured', 'InvalidGrant'], ['retry', 'TokenUnavailable'], ['retry', 'TokenUnavailable']], array_map(static fn (array $row): array => [$row['status'], $row['reason']], $results));
        $this->assertSame(0, $this->sentTo(self::FCM));
    }

    public function test_only_fitting_keys_are_accepted(): void
    {
        $this->assertNull(ApnsKey::from('kisa', 'TEAM123456', self::pem()));
        $this->assertNull(ApnsKey::from('ABCDE12345', 'TEAM123456', self::pem('secp384r1')));
        $this->assertNull(ApnsKey::from('ABCDE12345', 'TEAM123456', self::pem('rsa')));
        $this->assertNull(ApnsKey::from('ABCDE12345', 'TEAM123456', 'file:///etc/hosts'));
        $this->assertNotNull(FcmAccount::from(self::account()));
        $this->assertNull(FcmAccount::from(['private_key' => self::pem()] + self::account()));
        foreach (['type' => 'authorized_user', 'project_id' => 'x/../y', 'client_email' => 'a@example.test', 'private_key_id' => null] as $field => $value) {
            $this->assertNull(FcmAccount::from([$field => $value] + self::account()));
        }
    }
}
