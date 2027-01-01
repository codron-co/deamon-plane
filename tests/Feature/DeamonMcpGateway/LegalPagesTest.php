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

    public function test_default_pages_are_the_chatgpt_listing(): void
    {
        $this->get('/deamon/privacy?lang=en')->assertOk()->assertSee('Deamon for ChatGPT')->assertSee('OpenAI')->assertDontSee('Deamon for Claude')->assertDontSee('app=claude');
        $this->get('/deamon/support?lang=en&app=chatgpt')->assertOk()->assertSee('Deamon for ChatGPT')->assertSee('add the Deamon plugin');
        $this->get('/deamon/terms?lang=tr&app=other')->assertOk()->assertSee('Deamon for ChatGPT');
    }

    public function test_claude_variant_of_the_pages(): void
    {
        $this->get('/deamon/privacy?lang=en&app=claude')->assertOk()
            ->assertSee('Deamon for Claude')
            ->assertSee('We do not read your Claude conversations. We only receive the tool calls the assistant sends.')
            ->assertSee('Anthropic')
            ->assertDontSee('ChatGPT')
            ->assertDontSee('OpenAI');
        $this->get('/deamon/terms?lang=en&app=claude')->assertOk()->assertSee('Deamon for Claude')->assertDontSee('ChatGPT');
        $this->get('/deamon/support?lang=en&app=claude')->assertOk()
            ->assertSee('Deamon for Claude')
            ->assertSee('Add custom connector')
            ->assertSee('https://mcp.codron.co/deamon/mcp')
            ->assertSee('claude mcp add --transport http deamon')
            ->assertSee('app=claude', false)
            ->assertDontSee('ChatGPT')
            ->assertDontSee('/deamon/demo', false);

        $this->get('/deamon/privacy?lang=tr&app=claude')->assertOk()->assertSee('Deamon for Claude')->assertSee('Claude sohbetlerinizi okumayız')->assertDontSee('ChatGPT');
        $this->get('/deamon/terms?lang=tr&app=claude')->assertOk()->assertDontSee('ChatGPT');
        $this->get('/deamon/support?lang=tr&app=claude')->assertOk()->assertSee('Özel bağlayıcı olarak')->assertDontSee('ChatGPT');
    }

    public function test_claude_layout_links_keep_the_app_parameter(): void
    {
        $html = $this->get('/deamon/privacy?lang=en&app=claude')->assertOk()->getContent();
        $this->assertStringContainsString('lang=tr&amp;app=claude', $html);
        $this->assertStringContainsString('page=support', preg_replace('#/deamon/(\w+)\?#', 'page=$1&', $html));
        $this->assertMatchesRegularExpression('#/deamon/support\?[^"]*app=claude#', $html);
    }

    public function test_demo_page_stays_chatgpt_only(): void
    {
        $this->get('/deamon/demo?lang=en&app=claude')->assertOk()->assertSee('Deamon for ChatGPT');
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
