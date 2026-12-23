<?php

namespace Tests\Feature\MailCustomers;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * The mail panel (public/js/mail-panel.js) offers everything the mail API can do: every endpoint
 * in the route file has a caller, and the page hands its options over safely.
 */
class MailPanelPageTest extends TestCase
{
    public function test_every_mail_endpoint_has_a_caller_in_the_panel(): void
    {
        $routes = $this->routeEndpoints();
        $this->assertGreaterThan(35, count($routes), 'The endpoint list could not be read.');

        $panel = $this->panelEndpoints();
        $this->assertSame([], array_values(array_diff($routes, $panel)), 'Endpoints without an entry in mail-panel.js.');
        $this->assertSame([], array_values(array_diff($panel, $routes)), 'mail-panel.js lists endpoints that do not exist.');
    }

    public function test_every_entry_of_the_panel_endpoint_list_is_used(): void
    {
        // Pages name their reads in RENDER as `read: ['overview', …]`.
        $script = $this->script();
        preg_match_all("/read: \[([^\]]+)\]/", $script, $lists);
        preg_match_all("/'(\w+)'/", implode(',', $lists[1]), $reads);

        foreach (array_keys($this->panelEndpoints()) as $name) {
            $this->assertTrue(
                preg_match("/\b(?:call|read)\('".$name."'/", $script) === 1 || in_array($name, $reads[1], true),
                "The endpoint '{$name}' is listed in mail-panel.js but never called.",
            );
        }
    }

    public function test_api_text_never_becomes_html(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/innerHTML|outerHTML|insertAdjacentHTML|document\.write|DOMParser|createContextualFragment|\beval\(/',
            $this->script(),
        );
    }

    public function test_the_panel_uses_no_browser_dialogs_and_stores_nothing(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/\b(?:window\.)?(?:confirm|alert|prompt)\(|localStorage|sessionStorage|document\.cookie/',
            $this->script(),
        );
    }

    public function test_panel_styles_stay_inside_the_panel(): void
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(public_path('css/mail-panel.css')));
        $css = (string) preg_replace('/@keyframes[^{]+\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/', '', $css);
        $css = (string) preg_replace('/@media[^{]+\{/', '', $css);

        preg_match_all('/([^{}]+)\{[^{}]*\}/', $css, $rules);
        $this->assertNotEmpty($rules[1]);
        foreach ($rules[1] as $selectors) {
            foreach (explode(',', $selectors) as $selector) {
                $selector = trim($selector);
                $this->assertMatchesRegularExpression('/^(?:\[data-theme="dark"\] )?\.mail-(?:panel|portal)(?![\w])|^\.mail-panel--/', $selector, "'{$selector}' reaches outside the panel.");
            }
        }
    }

    public function test_panel_page_hands_over_its_options_escaped(): void
    {
        $options = [
            'base' => '/api',
            'csrf' => 'token-1',
            'page' => 'kutular',
            'favorites' => ['info@ornek.com'],
            'header' => ['title' => 'Çeyiz "Yolu" <script>alert(1)</script>', 'account' => ['name' => 'Ayşe', 'email' => 'ayse@example.com']],
            'urls' => ['login' => '/giris', 'pages' => ['kutular' => '/kutular']],
        ];

        $html = view('mail-portal.panel', ['panel' => $options])->render();

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('css/mail-panel.css?v=', $html);
        $this->assertStringContainsString('js/mail-panel.js?v=', $html);
        $this->assertStringContainsString('noindex', $html);

        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
        $element = (new \DOMXPath($document))->query('//*[@data-mail-panel]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $element);
        $this->assertSame($options, json_decode($element->getAttribute('data-mail-panel'), true));
    }

    public function test_layout_centres_a_simple_form(): void
    {
        $html = Blade::render(<<<'BLADE'
            @extends('mail-portal.layout')
            @section('title', 'Giriş')
            @section('form')
                <h1 class="mp-title">Giriş</h1>
            @endsection
            BLADE);

        $this->assertStringContainsString('<title>Giriş</title>', $html);
        $this->assertMatchesRegularExpression('~<main class="mail-panel mp-auth"><div class="mp-auth-in">\s*<h1 class="mp-title">Giriş</h1>~', $html);
        $this->assertStringNotContainsString('mail-panel.js', $html);
    }

    /**
     * The endpoint list shared by the CMS, the customer page and the operator page.
     *
     * @return list<string>
     */
    private function routeEndpoints(): array
    {
        $source = (string) file_get_contents(base_path('routes/comail-endpoints.php'));
        preg_match_all("/Route::(get|post|put|patch|delete)\('([^']+)'/", $source, $found, PREG_SET_ORDER);

        $out = [];
        foreach ($found as [, $method, $path]) {
            // Site SMTP belongs to a site's own settings, not to the customer screen.
            if (! str_starts_with($path, '/smtp-')) {
                $out[] = strtoupper($method).' '.$path;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string> name => "METHOD /path"
     */
    private function panelEndpoints(): array
    {
        $script = $this->script();
        $start = strpos($script, 'const ENDPOINTS = {');
        $this->assertNotFalse($start);
        $list = substr($script, $start, strpos($script, '};', $start) - $start);
        preg_match_all("/(\w+): \['([A-Z]+)', '([^']+)'\]/", $list, $found, PREG_SET_ORDER);

        $out = [];
        foreach ($found as [, $name, $method, $path]) {
            $out[$name] = $method.' '.$path;
        }

        return $out;
    }

    private function script(): string
    {
        return (string) file_get_contents(public_path('js/mail-panel.js'));
    }
}
