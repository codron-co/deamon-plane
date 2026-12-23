<?php

namespace Tests\Feature\SearchConsole;

use App\Enums\OpsRole;
use App\Models\AuditLog;
use App\Models\SearchConsoleSetting;
use App\Services\SearchConsole\GoogleOAuth;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class SearchConsoleSettingsTest extends SearchConsoleTestCase
{
    public function test_everybody_reads_and_only_the_super_admin_changes(): void
    {
        $this->connectGoogle();

        foreach ([OpsRole::Viewer, OpsRole::Operator] as $role) {
            $this->actingAs($this->user($role));
            $page = $this->get(route('ops.search-console.edit'))->assertOk()->assertSee('seo@example.test')->assertSee(GoogleOAuth::redirectUri());
            $this->assertNoSecret((string) $page->getContent());
            $page->assertDontSee('action="'.route('ops.search-console.connect').'"', false);
            $this->put(route('ops.search-console.update'), ['client_id' => 'x'])->assertForbidden();
            $this->post(route('ops.search-console.connect'))->assertForbidden();
            $this->get(route('ops.search-console.callback'))->assertForbidden();
            $this->delete(route('ops.search-console.disconnect'))->assertForbidden();
        }
        $this->assertTrue(SearchConsoleSetting::current()->isConnected());

        auth()->logout();
        $this->get(route('ops.search-console.edit'))->assertRedirect(route('login'));
    }

    public function test_the_secret_is_stored_encrypted_and_blank_keeps_it(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->put(route('ops.search-console.update'), ['client_id' => 'client-1.apps.googleusercontent.com', 'client_secret' => 'fake-client-secret'])
            ->assertRedirect(route('ops.search-console.edit'));
        $this->put(route('ops.search-console.update'), ['client_id' => 'client-1.apps.googleusercontent.com', 'client_secret' => ''])->assertSessionHasNoErrors();

        $settings = SearchConsoleSetting::query()->sole();
        $this->assertSame('fake-client-secret', $settings->client_secret);
        $this->assertNoSecret((string) $settings->getRawOriginal('client_secret'));
        $this->assertNoSecret((string) $this->get(route('ops.search-console.edit'))->assertOk()->getContent());
        $this->assertSame(2, AuditLog::query()->where('action', 'search_console.settings_updated')->count());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());

        // A refused value is not written back into the page either.
        $this->from(route('ops.search-console.edit'))->followingRedirects()
            ->put(route('ops.search-console.update'), ['client_id' => 'x y', 'client_secret' => 'fake-client-secret'])
            ->assertOk()->assertDontSee('fake-client-secret');
    }

    public function test_connecting_asks_for_read_only_offline_access(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->post(route('ops.search-console.connect'))->assertRedirect(route('ops.search-console.edit'))->assertSessionHas('error');

        $this->client();
        $query = $this->start();

        $this->assertNotSame('', $query['state']);
        unset($query['state']);
        $this->assertSame([
            'client_id' => 'client-1.apps.googleusercontent.com',
            'redirect_uri' => GoogleOAuth::redirectUri(),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/webmasters.readonly openid email',
            'access_type' => 'offline',
            'prompt' => 'consent',
        ], $query);
    }

    public function test_the_callback_stores_the_connection_once(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->client();
        $this->google[self::TOKEN] = $this->tokens();
        $state = $this->start()['state'];

        $this->get(route('ops.search-console.callback', ['state' => $state, 'code' => 'one-time-code']))
            ->assertRedirect(route('ops.search-console.edit'))->assertSessionHas('status');

        $sent = $this->sent(self::TOKEN)[0];
        $this->assertSame(['authorization_code', 'one-time-code', GoogleOAuth::redirectUri(), 'fake-client-secret'], [$sent['grant_type'], $sent['code'], $sent['redirect_uri'], $sent['client_secret']]);
        $settings = SearchConsoleSetting::query()->sole();
        $this->assertSame(['connected', 'fake-refresh-token', 'fake-access-token', 'seo@example.test'], [$settings->state(), $settings->refresh_token, $settings->access_token, $settings->account_email]);
        $this->assertNoSecret((string) json_encode($settings->getAttributes()));
        $this->assertSame(1, AuditLog::query()->where('action', 'search_console.connected')->count());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());
        $this->assertStringNotContainsString('one-time-code', (string) AuditLog::query()->get()->toJson());
        $this->assertNoSecret((string) $this->get(route('ops.search-console.edit'))->assertSee('seo@example.test')->getContent());

        // The state is used up.
        $this->get(route('ops.search-console.callback', ['state' => $state, 'code' => 'one-time-code']))->assertSessionHas('error');
        $this->assertCount(1, $this->sent(self::TOKEN));
    }

    public function test_a_wrong_state_never_reaches_google(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->client();
        $callback = fn (array $query) => $this->get(route('ops.search-console.callback', $query))
            ->assertRedirect(route('ops.search-console.edit'))->assertSessionHas('error', __('search_console.flash.state_mismatch'));

        $callback(['code' => 'c', 'state' => 'never-started']);

        // A wrong try uses the state up.
        $state = $this->start()['state'];
        $callback(['code' => 'c', 'state' => $state.'x']);
        $callback(['code' => 'c', 'state' => $state]);

        $state = $this->start()['state'];
        $callback(['code' => 'c']);

        $state = $this->start()['state'];
        $this->travel(11)->minutes();
        $callback(['code' => 'c', 'state' => $state]);

        // Another user in the same browser session.
        $state = $this->start()['state'];
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $callback(['code' => 'c', 'state' => $state]);

        Http::assertNothingSent();
        $this->assertFalse(SearchConsoleSetting::current()->hasConnection());
    }

    public function test_a_failed_connection_says_why_and_keeps_the_old_one(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->connectGoogle();

        $this->get(route('ops.search-console.callback', ['state' => $this->start()['state'], 'error' => 'access_denied']))
            ->assertSessionHas('error', __('search_console.flash.denied'));

        foreach ([
            'scope_missing' => ['scope' => 'openid email'] + $this->tokens(),
            'no_refresh_token' => array_diff_key($this->tokens(), ['refresh_token' => 1]),
            'invalid_client' => fn () => Http::response(['error' => 'invalid_client'], 401),
        ] as $error => $answer) {
            $this->google[self::TOKEN] = $answer;
            $this->get(route('ops.search-console.callback', ['state' => $this->start()['state'], 'code' => 'c']))
                ->assertSessionHas('error', __('search_console.errors.'.$error));
        }

        $this->assertSame('seo@example.test', SearchConsoleSetting::current()->account_email);
        $this->assertTrue(SearchConsoleSetting::current()->isConnected());
        $this->assertNoSecret((string) AuditLog::query()->get()->toJson());
    }

    public function test_a_broken_connection_is_visible_and_can_be_renewed(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->connectGoogle(['broken_at' => now(), 'last_error' => 'invalid_grant', 'last_error_at' => now()]);

        $this->get(route('ops.search-console.edit'))->assertOk()
            ->assertSee(__('search_console.state.broken'))->assertSee(__('search_console.errors.invalid_grant'));

        $this->google[self::TOKEN] = $this->tokens();
        $this->get(route('ops.search-console.callback', ['state' => $this->start()['state'], 'code' => 'c']));
        $settings = SearchConsoleSetting::current();
        $this->assertTrue($settings->isConnected());
        $this->assertNull($settings->last_error);
    }

    public function test_disconnecting_forgets_the_account_also_when_google_is_away(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->connectGoogle();

        $revoked = null;
        $this->google[GoogleOAuth::REVOKE_URL] = function (Request $request) use (&$revoked) {
            $revoked = $request->data()['token'] ?? null;

            throw new ConnectionException('timed out');
        };
        $this->delete(route('ops.search-console.disconnect'))->assertRedirect(route('ops.search-console.edit'))->assertSessionHas('status');

        $settings = SearchConsoleSetting::current();
        $this->assertSame(['ready', null, null, null], [$settings->state(), $settings->refresh_token, $settings->access_token, $settings->account_email]);
        $this->assertSame(1, AuditLog::query()->where('action', 'search_console.disconnected')->count());
        $this->assertSame('fake-refresh-token', $revoked);
    }

    public function test_another_client_id_drops_the_connection(): void
    {
        $this->actingAs($this->user(OpsRole::SuperAdmin));
        $this->connectGoogle();

        $this->put(route('ops.search-console.update'), ['client_id' => 'client-1.apps.googleusercontent.com', 'client_secret' => 'fake-new-secret']);
        $this->assertTrue(SearchConsoleSetting::current()->isConnected());

        $this->put(route('ops.search-console.update'), ['client_id' => 'client-2.apps.googleusercontent.com'])->assertSessionHas('status', __('search_console.flash.saved_reconnect'));
        $this->assertSame('ready', SearchConsoleSetting::current()->state());
    }

    private function client(): void
    {
        SearchConsoleSetting::query()->create(['client_id' => 'client-1.apps.googleusercontent.com', 'client_secret' => 'fake-client-secret']);
    }

    /**
     * @return array<string, string> the query of the address the browser is sent to
     */
    private function start(): array
    {
        $location = (string) $this->post(route('ops.search-console.connect'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        $this->assertNoSecret($location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function tokens(): array
    {
        $claims = rtrim(strtr(base64_encode((string) json_encode(['email' => 'seo@example.test'])), '+/', '-_'), '=');

        return [
            'access_token' => 'fake-access-token', 'expires_in' => 3599, 'refresh_token' => 'fake-refresh-token',
            'scope' => 'openid https://www.googleapis.com/auth/userinfo.email '.GoogleOAuth::SCOPE, 'token_type' => 'Bearer', 'id_token' => 'x.'.$claims.'.y',
        ];
    }
}
