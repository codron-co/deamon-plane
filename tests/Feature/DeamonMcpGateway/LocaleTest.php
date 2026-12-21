<?php

namespace Tests\Feature\DeamonMcpGateway;

class LocaleTest extends DeamonMcpGatewayTestCase
{
    public function test_authorize_page_is_turkish_without_a_language_preference(): void
    {
        $clientId = (string) $this->registerClient()->json('client_id');

        $this->browser()->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertSee('<html lang="tr"', false)
            ->assertSee("Deamon sitenizi ChatGPT'ye bağlayın")
            ->assertSee('Sitenizin adresi');
    }

    public function test_authorize_page_is_english_for_english_browsers(): void
    {
        $clientId = (string) $this->registerClient()->json('client_id');

        $this->browser()->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertSee('<html lang="en"', false)
            ->assertSee('Connect your Deamon site to ChatGPT')
            ->assertSee('Your site address')
            ->assertSee('placeholder="example.com"', false)
            ->assertDontSee('Sitenizin adresi');
    }

    public function test_authorize_page_is_turkish_for_turkish_browsers(): void
    {
        $clientId = (string) $this->registerClient()->json('client_id');

        $this->browser()->withHeader('Accept-Language', 'tr-TR,tr;q=0.9,en-US;q=0.8')
            ->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertSee('<html lang="tr"', false)
            ->assertSee("Deamon sitenizi ChatGPT'ye bağlayın");
    }

    public function test_only_the_first_preference_counts(): void
    {
        $clientId = (string) $this->registerClient()->json('client_id');

        $this->browser()->withHeader('Accept-Language', 'de-DE,tr;q=0.5')
            ->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertSee('Connect your Deamon site to ChatGPT');
    }

    public function test_error_pages_follow_the_browser_language(): void
    {
        $this->site();
        $clientId = (string) $this->registerClient()->json('client_id');
        $evil = $this->authorizeParams($clientId, ['redirect_uri' => 'https://evil.example/cb']);

        $this->browser()->withHeader('Accept-Language', 'en-GB')
            ->get('/deamon/oauth/authorize?'.http_build_query($evil))
            ->assertStatus(400)
            ->assertSee('Connection failed')
            ->assertSee('The return address does not match this app&#039;s registration.', false);

        $this->browser()->withHeader('Accept-Language', '')
            ->get('/deamon/oauth/authorize?'.http_build_query($evil))
            ->assertStatus(400)
            ->assertSee('Bağlantı kurulamadı')
            ->assertSee('Dönüş adresi bu uygulamanın kaydıyla eşleşmiyor.');

        $this->withHeader('Accept-Language', 'en-US')
            ->get('/deamon/oauth/authorize?'.http_build_query($this->authorizeParams('missing-client')))
            ->assertStatus(400)
            ->assertSee('This app registration was not found.');
    }

    public function test_site_refusal_is_explained_in_english_to_english_browsers(): void
    {
        $this->site();
        $this->codeAnswer = ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'Paketinizde en çok 2 bağlantı var.']];
        [, , $state] = $this->startAtSite();

        $this->browser()->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->get('/deamon/oauth/site-callback?'.http_build_query(['code' => 'c', 'state' => $state]))
            ->assertStatus(502)
            ->assertSee('Your site turned down the connection.')
            ->assertSee('Back to the app')
            ->assertDontSee('Paketinizde');
    }

    public function test_address_form_errors_are_english_for_english_browsers(): void
    {
        $this->site();
        $clientId = (string) $this->registerClient()->json('client_id');
        $pending = $this->openPage($clientId);

        $this->withHeader('Accept-Language', 'en-US')
            ->submitSite($pending, ['site' => 'unknown.example.test'])
            ->assertStatus(422)
            ->assertSee('This address is not a Deamon site');
    }
}
