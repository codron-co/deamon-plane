<?php

namespace App\Http\Controllers\DeamonMcp;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;

/**
 * Public listing pages of the Deamon ChatGPT plugin (privacy, terms, support, demo) under
 * https://mcp.codron.co/deamon/{page}. English for non-Turkish browsers, Turkish otherwise;
 * `?lang=en|tr` overrides so each language has a stable link.
 */
class LegalController extends Controller
{
    public const PAGES = ['privacy', 'terms', 'support', 'demo'];

    public function __invoke(Request $request, string $page): Response
    {
        abort_unless(in_array($page, self::PAGES, true), 404);

        $lang = $request->query('lang');
        if (! in_array($lang, ['en', 'tr'], true)) {
            $preferred = $request->getLanguages()[0] ?? null;
            $lang = $preferred === null || str_starts_with(strtolower($preferred), 'tr') ? 'tr' : 'en';
        }
        App::setLocale($lang);

        return response()
            ->view("deamon-mcp.legal.{$page}-{$lang}", ['page' => $page, 'lang' => $lang])
            ->header('Cache-Control', 'public, max-age=3600')
            ->header('Vary', 'Accept-Language');
    }
}
