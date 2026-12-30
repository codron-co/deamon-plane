<?php

namespace Tests\Feature\DeamonMcpGateway;

class LegalPagesTest extends DeamonMcpGatewayTestCase
{
    public function test_pages_render_in_turkish_without_preference(): void
    {
        $this->get('/deamon/privacy')->assertOk()->assertSee('Gizlilik Politikası')->assertSee('lang="tr"', false);
        $this->get('/deamon/terms')->assertOk()->assertSee('Kullanım Koşulları');
        $this->get('/deamon/support')->assertOk()->assertSee('info@codron.co');
    }

    public function test_pages_render_in_english_for_english_browsers(): void
    {
        $headers = ['Accept-Language' => 'en-US,en;q=0.9'];
        $this->get('/deamon/privacy', $headers)->assertOk()->assertSee('Privacy Policy')->assertSee('lang="en"', false);
        $this->get('/deamon/terms', $headers)->assertOk()->assertSee('Terms of Use');
        $this->get('/deamon/support', $headers)->assertOk()->assertSee('Connect your website');
    }

    public function test_lang_query_overrides_browser(): void
    {
        $this->get('/deamon/privacy?lang=en')->assertOk()->assertSee('Privacy Policy');
        $this->get('/deamon/privacy?lang=tr', ['Accept-Language' => 'en-US'])->assertOk()->assertSee('Gizlilik Politikası');
        $this->get('/deamon/privacy?lang=de', ['Accept-Language' => 'en-US'])->assertOk()->assertSee('Privacy Policy');
    }

    public function test_demo_page_embeds_the_recording_in_both_languages(): void
    {
        $this->get('/deamon/demo')->assertOk()->assertSee('Tanıtım')->assertSee('deamon-mcp-media/demo.mp4');
        $this->get('/deamon/demo', ['Accept-Language' => 'en-US'])->assertOk()->assertSee('Undo that change')->assertSee('<video', false);
        $this->assertFileExists(public_path('deamon-mcp-media/demo.mp4'));
    }

    public function test_unknown_page_is_not_found_and_gateway_routes_are_untouched(): void
    {
        $this->get('/deamon/admin')->assertNotFound();
        $this->get('/deamon/mcp')->assertStatus(405);
    }

    public function test_pages_are_reachable_on_the_gateway_host(): void
    {
        $this->get('https://mcp.codron.co/deamon/privacy?lang=en')->assertOk()->assertSee('mcp.codron.co');
    }
}
