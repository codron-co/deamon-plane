<?php

namespace App\Http\Controllers\DeamonMcp;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * Public listing pages of the Deamon MCP connector (privacy, terms, support, demo) under
 * https://mcp.codron.co/deamon/{page}. English for non-Turkish browsers, Turkish otherwise;
 * `?lang=en|tr` overrides so each language has a stable link.
 *
 * `?app=claude` renders the pages for the Claude Connectors Directory ("Deamon for Claude",
 * Claude connection steps). Without it (or with `app=chatgpt`) the pages stay the ChatGPT
 * listing pages the OpenAI listing links to. The demo recording is ChatGPT-only and
 * ignores `app`.
 */
class LegalController extends Controller
{
    public const PAGES = ['privacy', 'terms', 'support', 'demo'];

    public const APPS = ['chatgpt', 'claude'];

    public function __invoke(Request $request, string $page): Response
    {
        abort_unless(in_array($page, self::PAGES, true), 404);

        $lang = $request->query('lang');
        if (! in_array($lang, ['en', 'tr'], true)) {
            $preferred = $request->getLanguages()[0] ?? null;
            $lang = $preferred === null || str_starts_with(strtolower($preferred), 'tr') ? 'tr' : 'en';
        }
        App::setLocale($lang);

        $app = $request->query('app');
        if (! in_array($app, self::APPS, true) || $page === 'demo') {
            $app = 'chatgpt';
        }
        $claude = $app === 'claude';

        return response()
            ->view("deamon-mcp.legal.{$page}-{$lang}", [
                'page' => $page,
                'lang' => $lang,
                'app' => $app,
                'claude' => $claude,
                'brand' => $claude ? 'Claude' : 'ChatGPT',
                'term' => $claude ? 'connector' : 'plugin',
            ])
            ->header('Cache-Control', 'public, max-age=3600')
            ->header('Vary', 'Accept-Language');
    }
}
